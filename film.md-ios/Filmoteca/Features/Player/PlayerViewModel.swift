import AVFoundation
import Foundation
import Observation
import OSLog

/// A selectable subtitle or audio track exposed to the player UI.
struct PlayerMediaOption: Identifiable, Hashable {
    let id: String
    let title: String
}

/// Caps the HLS variant the player is allowed to pick.
///
/// AVPlayer always adapts to the network, so these are ceilings rather than
/// fixed resolutions — `auto` removes the cap entirely.
enum PlaybackQuality: String, CaseIterable, Identifiable {
    case auto, high, medium, low

    var id: String { rawValue }

    /// Peak bitrate in bits per second; `0` means unlimited.
    var preferredPeakBitRate: Double {
        switch self {
        case .auto: 0
        case .high: 6_000_000
        case .medium: 3_000_000
        case .low: 1_200_000
        }
    }
}

@MainActor @Observable
final class PlayerViewModel {
    enum LoadingState: Equatable {
        case idle
        case loading
        case ready
        case failed(String)
    }

    /// Playback speeds offered in the settings sheet.
    static let availableSpeeds: [Float] = [0.5, 0.75, 1.0, 1.25, 1.5, 2.0]

    /// How often the progress observer fires, and therefore the granularity of
    /// the watch-time counter below.
    static let progressTickSeconds: Double = 10

    /// Cumulative seconds actually watched in this session.
    ///
    /// The API stores `max(stored, received)`, so it needs a running total — not
    /// a per-tick delta. Sending a constant made every mobile session report the
    /// same handful of seconds, which under-counted iOS in the watch-time
    /// aggregates used for cost and royalty reporting.
    private var watchedSeconds: Double = 0

    // MARK: - Advertising

    /// Breaks for this playback. `playedBreakIDs` is what stops a break from
    /// repeating after the viewer seeks backwards.
    private(set) var activeAdBreak: AdBreak?
    private var adBreaks: [AdBreak] = []
    private var playedBreakIDs: Set<UUID> = []
    private var adsTask: Task<Void, Never>?
    private var adsTimeoutTask: Task<Void, Never>?
    /// The break list has come back (or timed out), so a pre-roll decision exists.
    private var adsResolved = false
    /// The native player is ready and waiting only on the pre-roll decision.
    private var contentWaitingForAds = false
    /// `false` while a pre-roll may still play. Embedded / web-fallback players
    /// are only mounted once this flips, since an iframe cannot be paused for an ad.
    private(set) var contentReleased = false
    /// A slow ad server must not hold the film back for long — same as the web client.
    private static let adsResolveTimeout: Duration = .seconds(4)
    private let ads: AdService
    private let contentID: String?
    private let accountProfileID: String?

    private let playback: any PlaybackRepositoryProtocol
    private let configuration: AppConfiguration
    private(set) var player: AVPlayer?
    private(set) var loadingState: LoadingState
    let request: PlayerRequest
    private(set) var playbackRefusal: String?
    private var playbackDisposed = false
    private var playbackVerificationAt = Date()
    private var playbackRunning = false
    private var accessWatchdogTask: Task<Void, Never>?
    private var accessExpiryTask: Task<Void, Never>?
    private var timeControlObserver: NSKeyValueObservation?
    private var observer: Any?
    private var itemStatusObserver: NSKeyValueObservation?
    private var playbackFailureObserver: NSObjectProtocol?
    private var playbackCompletionObserver: NSObjectProtocol?
    private var fairPlayLoader: BunnyFairPlayResourceLoader?
    private var preparationTask: Task<Void, Never>?
    private var readinessTimeoutTask: Task<Void, Never>?
    private let logger = Logger(subsystem: "md.filmoteca.ios", category: "Player")

    // MARK: - Track, quality and speed selection

    private(set) var subtitleOptions: [PlayerMediaOption] = []
    private(set) var audioOptions: [PlayerMediaOption] = []
    /// `nil` means subtitles are off.
    private(set) var selectedSubtitleID: String?
    private(set) var selectedAudioID: String?
    private(set) var quality: PlaybackQuality = .auto
    private(set) var speed: Float = 1.0

    private var legibleGroup: AVMediaSelectionGroup?
    private var audibleGroup: AVMediaSelectionGroup?
    private var mediaOptionsTask: Task<Void, Never>?

    /// Embedded (iframe) sources are driven by the remote page, so the native
    /// settings sheet only applies once we own an `AVPlayer`.
    var hasPlaybackSettings: Bool {
        if case .embedded = request.source { return false }
        return player != nil
    }

    init(request: PlayerRequest, container: AppContainer, accountProfileID: String? = nil) {
        self.request = request
        playback = container.playbackRepository
        configuration = container.configuration
        ads = container.adService
        contentID = request.tracking?.contentID
        self.accountProfileID = accountProfileID
        if case .native(let url) = request.source {
            let item = AVPlayerItem(url: url)
            Self.applyNowPlayingMetadata(to: item, title: request.title)
            player = AVPlayer(playerItem: item)
            loadingState = .ready
        } else {
            player = nil
            loadingState = request.source.isEmbedded ? .ready : .idle
        }
    }

    func start() {
        // Ads are resolved for every source and in parallel with FairPlay
        // preparation. They used to be requested only once native playback had
        // started, so the Bunny web fallback and embedded sources never showed
        // any ad — while the web client, which requests them up front, did.
        loadAdBreaks()

        switch request.source {
        case .native:
            guard let player else { return }
            beginPlayback(player)
        case .embedded:
            break
        case .bunny(let reference):
            guard preparationTask == nil, player == nil else {
                if contentReleased, activeAdBreak == nil { player?.play() }
                return
            }
            loadingState = .loading
            preparationTask = Task { [weak self] in
                await self?.prepareBunny(reference)
            }
        }
    }

    func retry() {
        cleanupPlayer()
        loadingState = .idle
        start()
    }

    private func prepareBunny(_ reference: BunnyVideoReference) async {
        do {
            let service = BunnyStreamService(refererURL: configuration.webBaseURL)
            let playlistURL = try await service.playlistURL(for: reference)
            try Task.checkCancellation()

            let loader = BunnyFairPlayResourceLoader(
                reference: reference,
                refererURL: configuration.webBaseURL
            )
            let item = loader.playerItem(playlistURL: playlistURL)
            Self.applyNowPlayingMetadata(to: item, title: request.title)
            let player = AVPlayer(playerItem: item)
            player.automaticallyWaitsToMinimizeStalling = true

            fairPlayLoader = loader
            self.player = player
            observe(item: item, player: player)
            scheduleReadinessTimeout()
        } catch is CancellationError {
            return
        } catch {
            logger.error("Bunny preparation failed: \(error.localizedDescription, privacy: .public)")
            loadingState = .failed(error.localizedDescription)
            preparationTask = nil
        }
    }

    private func observe(item: AVPlayerItem, player: AVPlayer) {
        itemStatusObserver = item.observe(\.status, options: [.initial, .new]) { [weak self, weak player] item, _ in
            Task { @MainActor in
                guard let self, let player else { return }
                switch item.status {
                case .readyToPlay:
                    self.readinessTimeoutTask?.cancel()
                    self.readinessTimeoutTask = nil
                    self.loadingState = .ready
                    self.preparationTask = nil
                    self.beginPlayback(player)
                case .failed:
                    self.readinessTimeoutTask?.cancel()
                    self.readinessTimeoutTask = nil
                    let message = item.error?.localizedDescription ?? "Fluxul DRM nu a putut fi redat."
                    self.logger.error("AVPlayer item failed: \(message, privacy: .public)")
                    player.pause()
                    self.player = nil
                    self.loadingState = .failed(message)
                    self.preparationTask = nil
                case .unknown:
                    break
                @unknown default:
                    break
                }
            }
        }

        playbackFailureObserver = NotificationCenter.default.addObserver(
            forName: .AVPlayerItemFailedToPlayToEndTime,
            object: item,
            queue: .main
        ) { [weak self] notification in
            let message = (notification.userInfo?[AVPlayerItemFailedToPlayToEndTimeErrorKey] as? NSError)?
                .localizedDescription ?? "Redarea video s-a întrerupt."
            Task { @MainActor in
                guard let self else { return }
                self.logger.error("Playback failed: \(message, privacy: .public)")
                self.loadingState = .failed(message)
            }
        }
    }

    private func scheduleReadinessTimeout() {
        readinessTimeoutTask?.cancel()
        readinessTimeoutTask = Task { [weak self] in
            try? await Task.sleep(for: .seconds(18))
            guard !Task.isCancelled, let self, self.loadingState == .loading else { return }
            self.logger.error("Native FairPlay playback timed out before becoming ready.")
            self.player?.pause()
            self.player = nil
            self.loadingState = .failed("Licența FairPlay nu a răspuns la timp.")
            self.preparationTask = nil
        }
    }

    private func beginPlayback(_ player: AVPlayer) {
        configureAudioSession()
        if request.startPosition > 2, player.currentTime().seconds < 1 {
            player.seek(to: CMTime(seconds: request.startPosition, preferredTimescale: 600))
        }
        if let item = player.currentItem { loadMediaOptions(for: item) }
        // Hold the film until we know whether a pre-roll comes first, so the
        // viewer never sees the opening seconds flash before the ad.
        contentWaitingForAds = true
        releaseContentIfPossible()
        guard observer == nil else { return }
        timeControlObserver = player.observe(\.timeControlStatus, options: [.initial, .new]) { [weak self] player, _ in
            let playing = player.timeControlStatus == .playing
            let paused = player.timeControlStatus == .paused
            Task { @MainActor in
                if playing { self?.report(event: "play") }
                else if paused { self?.report(event: "pause") }
            }
        }
        observer = player.addPeriodicTimeObserver(forInterval: CMTime(seconds: Self.progressTickSeconds, preferredTimescale: 1), queue: .main) { [weak self] _ in
            Task { @MainActor in
                guard let self else { return }
                // Only count time that actually played; a paused or stalled
                // player still fires the periodic observer.
                if self.player?.timeControlStatus == .playing {
                    self.watchedSeconds += Self.progressTickSeconds
                    self.report(event: "progress")
                }
                self.checkMidRollBreak()
            }
        }
        if let item = player.currentItem {
            playbackCompletionObserver = NotificationCenter.default.addObserver(
                forName: .AVPlayerItemDidPlayToEndTime,
                object: item,
                queue: .main
            ) { [weak self] _ in
                Task { @MainActor in
                    self?.report(event: "complete")
                    self?.playBreak(placement: .postRoll)
                }
            }
        }
    }

    // MARK: - Ad breaks

    /// Resolves the ad breaks for this playback, then either plays the pre-roll
    /// or releases the film. Safe to call more than once.
    private func loadAdBreaks() {
        guard adsTask == nil, !adsResolved else { return }
        guard let contentID else {
            // Trailers and untracked sources carry no ads.
            finishAdResolution(with: [])
            return
        }

        let sessionToken = request.tracking?.sessionToken
        adsTask = Task { [weak self] in
            guard let self else { return }
            let resolved = await ads.breaks(
                contentID: contentID,
                sessionToken: sessionToken,
                accountProfileID: accountProfileID,
                authToken: KeychainStore.readToken()
            )
            guard !Task.isCancelled else { return }
            self.finishAdResolution(with: resolved)
        }
        adsTimeoutTask = Task { [weak self] in
            try? await Task.sleep(for: Self.adsResolveTimeout)
            guard !Task.isCancelled, let self, !self.adsResolved else { return }
            self.logger.info("Ad breaks timed out; starting the film without a pre-roll.")
            self.finishAdResolution(with: [])
        }
    }

    private func finishAdResolution(with breaks: [AdBreak]) {
        adsTimeoutTask?.cancel()
        adsTimeoutTask = nil
        guard !adsResolved else { return }
        adsResolved = true
        adBreaks = breaks
        if !breaks.isEmpty {
            logger.info("Resolved \(breaks.count, privacy: .public) ad break(s).")
        }

        if let preRoll = breaks.first(where: { $0.placement == .preRoll }) {
            present(preRoll)
        } else {
            releaseContentIfPossible()
        }
    }

    /// Starts the film once no pre-roll is pending.
    private func releaseContentIfPossible() {
        guard adsResolved, activeAdBreak == nil else { return }
        contentReleased = true
        if contentWaitingForAds, let player {
            contentWaitingForAds = false
            player.play()
        }
    }

    private func checkMidRollBreak() {
        guard activeAdBreak == nil, let player, player.timeControlStatus == .playing else { return }

        let position = player.currentTime().seconds
        guard position.isFinite else { return }

        guard let due = adBreaks.first(where: { candidate in
            candidate.placement == .midRoll
                && !playedBreakIDs.contains(candidate.id)
                && candidate.timeOffsetSeconds.isFinite
                && position >= candidate.timeOffsetSeconds
        }) else { return }

        present(due)
    }

    private func playBreak(placement: AdBreak.Placement) {
        guard activeAdBreak == nil,
              let due = adBreaks.first(where: { $0.placement == placement && !playedBreakIDs.contains($0.id) })
        else { return }

        present(due)
    }

    private func present(_ adBreak: AdBreak) {
        playedBreakIDs.insert(adBreak.id)
        player?.pause()
        activeAdBreak = adBreak
    }

    /// Resumes the film once the break ends, is skipped, or fails.
    func adBreakFinished() {
        let wasPostRoll = activeAdBreak?.placement == .postRoll
        activeAdBreak = nil
        guard !wasPostRoll else { return }
        if !contentReleased {
            releaseContentIfPossible()
            return
        }
        guard let player, player.currentItem != nil else { return }
        player.play()
    }

    /// Bunny's FairPlay path failed and the view swaps in the web player. Tear
    /// the native player down but keep the ad state, so a pre-roll still plays
    /// (or keeps playing) before the embedded film is mounted.
    func fallBackToWebPlayer() {
        preparationTask?.cancel()
        preparationTask = nil
        cleanupPlayer()
        loadingState = .ready
    }

    // MARK: - Playback settings

    /// Reads the subtitle and audio tracks the HLS stream advertises.
    ///
    /// Called once the item is ready — media selection groups are not populated
    /// before the master playlist has been parsed.
    private func loadMediaOptions(for item: AVPlayerItem) {
        mediaOptionsTask?.cancel()
        mediaOptionsTask = Task { [weak self] in
            let asset = item.asset
            let legible = try? await asset.loadMediaSelectionGroup(for: .legible)
            let audible = try? await asset.loadMediaSelectionGroup(for: .audible)

            guard !Task.isCancelled, let self else { return }

            self.legibleGroup = legible
            self.audibleGroup = audible
            self.subtitleOptions = Self.options(from: legible)
            self.audioOptions = Self.options(from: audible)

            let selection = item.currentMediaSelection
            if let legible, let current = selection.selectedMediaOption(in: legible) {
                self.selectedSubtitleID = legible.options.firstIndex(of: current).map(String.init)
            }
            if let audible, let current = selection.selectedMediaOption(in: audible) {
                self.selectedAudioID = audible.options.firstIndex(of: current).map(String.init)
            }
        }
    }

    private static func options(from group: AVMediaSelectionGroup?) -> [PlayerMediaOption] {
        guard let group else { return [] }
        return group.options.enumerated().map { index, option in
            PlayerMediaOption(id: String(index), title: option.displayName)
        }
    }

    /// Passing `nil` turns subtitles off.
    func selectSubtitle(id: String?) {
        selectedSubtitleID = id
        apply(optionID: id, in: legibleGroup)
    }

    func selectAudio(id: String?) {
        selectedAudioID = id
        apply(optionID: id, in: audibleGroup)
    }

    private func apply(optionID: String?, in group: AVMediaSelectionGroup?) {
        guard let group, let item = player?.currentItem else { return }

        guard let optionID, let index = Int(optionID), group.options.indices.contains(index) else {
            item.select(nil, in: group)
            return
        }

        item.select(group.options[index], in: group)
    }

    func selectQuality(_ newQuality: PlaybackQuality) {
        quality = newQuality
        player?.currentItem?.preferredPeakBitRate = newQuality.preferredPeakBitRate
    }

    func selectSpeed(_ newSpeed: Float) {
        speed = newSpeed
        guard let player else { return }
        // `defaultRate` keeps the speed after the user pauses and resumes.
        player.defaultRate = newSpeed
        if player.timeControlStatus != .paused { player.rate = newSpeed }
    }

    func stop() {
        preparationTask?.cancel()
        preparationTask = nil
        mediaOptionsTask?.cancel()
        mediaOptionsTask = nil
        readinessTimeoutTask?.cancel()
        readinessTimeoutTask = nil
        // "stop", not "pause": this tears the player down (view dismissed), which is what
        // marks the session as counted_as_view server-side — a plain pause-in-place never
        // calls this method.
        if player != nil { report(event: "stop") }
        timeControlObserver = nil
        accessExpiryTask?.cancel()
        accessWatchdogTask?.cancel()
        accessWatchdogTask = nil
        playbackDisposed = true
        cleanupPlayer()
        adsTask?.cancel()
        adsTask = nil
        adsTimeoutTask?.cancel()
        adsTimeoutTask = nil
        activeAdBreak = nil
    }

    private func cleanupPlayer() {
        readinessTimeoutTask?.cancel()
        readinessTimeoutTask = nil
        player?.pause()
        if let observer, let player { player.removeTimeObserver(observer) }
        observer = nil
        itemStatusObserver?.invalidate()
        itemStatusObserver = nil
        if let playbackFailureObserver { NotificationCenter.default.removeObserver(playbackFailureObserver) }
        playbackFailureObserver = nil
        if let playbackCompletionObserver { NotificationCenter.default.removeObserver(playbackCompletionObserver) }
        playbackCompletionObserver = nil
        player = nil
        fairPlayLoader = nil
        mediaOptionsTask?.cancel()
        mediaOptionsTask = nil
        contentWaitingForAds = false
        legibleGroup = nil
        audibleGroup = nil
        subtitleOptions = []
        audioOptions = []
        selectedSubtitleID = nil
        selectedAudioID = nil
    }

    /// Title shown on the lock screen, in Control Center and on the Picture in Picture window.
    private static func applyNowPlayingMetadata(to item: AVPlayerItem, title: String) {
        let titleItem = AVMutableMetadataItem()
        titleItem.identifier = .commonIdentifierTitle
        titleItem.value = title as NSString
        titleItem.extendedLanguageTag = "und"
        item.externalMetadata = [titleItem]
    }

    private func configureAudioSession() {
        do {
            let session = AVAudioSession.sharedInstance()
            try session.setCategory(.playback, mode: .moviePlayback)
            try session.setActive(true)
        } catch {
            logger.error("Audio session failed: \(error.localizedDescription, privacy: .public)")
        }
    }

    private func report(event: String) {
        guard let player, request.tracking != nil else { return }
        let position = player.currentTime().seconds
        let duration = player.currentItem?.duration.seconds ?? 0
        let watched = watchedSeconds
        recordProgress(position: position.isFinite ? max(position, 0) : 0, duration: duration.isFinite ? duration : 0, watched: watched, event: event)
    }

    func reportEmbedded(event: String, position: Double, duration: Double, watched: Double) {
        if event == "error" && request.tracking != nil {
            refusePlayback("Nu putem verifica accesul la redare. Încearcă din nou.")
            return
        }
        recordProgress(position: position, duration: duration, watched: watched, event: event)
    }

    private func recordProgress(position: Double, duration: Double, watched: Double, event: String) {
        guard let tracking = request.tracking, playbackRefusal == nil else { return }
        let playing = ["play", "playing", "heartbeat", "progress"].contains(event)
        if playing && !playbackRunning { playbackVerificationAt = Date() }
        playbackRunning = playing
        if accessWatchdogTask == nil {
            accessWatchdogTask = Task { [weak self] in
                while !Task.isCancelled {
                    try? await Task.sleep(for: .seconds(5))
                    guard !Task.isCancelled, let self else { return }
                    if self.playbackRunning && Date().timeIntervalSince(self.playbackVerificationAt) >= 85 {
                        self.refusePlayback("Conexiunea pentru verificarea accesului s-a întrerupt. Încearcă din nou.")
                        return
                    }
                }
            }
        }
        Task {
            do {
                let response = try await playback.track(tracking, position: max(0, position.rounded()), duration: max(0, duration.rounded()), watchTimeSeconds: watched, event: event)
                guard !playbackDisposed else { return }
                playbackVerificationAt = Date()
                if let expiry = response.session.expiresAt,
                   let date = ISO8601DateFormatter().date(from: expiry) {
                    accessExpiryTask?.cancel()
                    accessExpiryTask = Task { [weak self] in
                        try? await Task.sleep(for: .seconds(max(0, date.timeIntervalSinceNow)))
                        guard !Task.isCancelled else { return }
                        self?.refusePlayback("Perioada de vizionare a expirat.")
                    }
                }
            } catch let error as APIError where [401, 403, 404, 409].contains(error.status) {
                refusePlayback(error.localizedDescription)
            } catch {
                logger.warning("Playback check unavailable: \(error.localizedDescription, privacy: .public)")
            }
        }
    }

    private func refusePlayback(_ message: String) {
        playbackRefusal = message
        playbackRunning = false
        player?.pause()

    }
}

private extension MediaPlaybackSource {
    var isEmbedded: Bool {
        if case .embedded = self { return true }
        return false
    }
}
