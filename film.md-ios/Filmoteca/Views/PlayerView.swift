import AVKit
import SwiftUI
import WebKit

struct PlayerRequest: Identifiable {
    let id = UUID()
    let title: String
    let source: MediaPlaybackSource
    let startPosition: Double
    let contentSlug: String?
    var tracking: PlayerTrackingContext? = nil
}

struct PlayerView: View {
    @Environment(FilmotecaModel.self) private var app
    @Environment(\.dismiss) private var dismiss
    @State private var viewModel: PlayerViewModel
    @State private var bunnyWebFallbackURL: URL?
    @State private var settingsPresented = false

    private let adService: AdService

    init(request: PlayerRequest, container: AppContainer, accountProfileID: String? = nil) {
        adService = container.adService
        _viewModel = State(
            initialValue: PlayerViewModel(
                request: request,
                container: container,
                accountProfileID: accountProfileID
            )
        )
    }

    var body: some View {
        ZStack {
            Color.black.ignoresSafeArea()
            if let refusal = viewModel.playbackRefusal {
                Text(refusal).foregroundStyle(.white).multilineTextAlignment(.center).padding(32)
            } else {
            switch viewModel.request.source {
            case .native:
                if let player = viewModel.player { SystemVideoPlayer(player: player).ignoresSafeArea() }
            case .embedded(let embedURL, _):
                embeddedPlayer(url: embedURL)
            case .bunny(let reference):
                if let bunnyWebFallbackURL {
                    embeddedPlayer(url: bunnyWebFallbackURL)
                } else {
                    bunnyPlayer
                        .onChange(of: viewModel.loadingState) { _, state in
                            guard case .failed = state else { return }
                            // Keeps the ad state: a pre-roll still runs before the web player.
                            viewModel.fallBackToWebPlayer()
                            withAnimation(.easeInOut(duration: 0.25)) {
                                bunnyWebFallbackURL = reference.embedURL
                            }
                        }
                }
            }

            }

            VStack {
                HStack(spacing: 13) {
                    Button { dismiss() } label: {
                        Image(systemName: "xmark")
                            .font(.headline.weight(.bold))
                            .frame(width: 44, height: 44)
                            .background(.black.opacity(0.7), in: Circle())
                            .overlay(Circle().stroke(.white.opacity(0.18)))
                    }
                    .accessibilityLabel(app.tr("Închide playerul"))

                    Text(viewModel.request.title)
                        .font(.headline)
                        .lineLimit(1)
                        .shadow(radius: 5)
                    Spacer()

                    if case .embedded(_, let originalURL) = viewModel.request.source {
                        Link(destination: originalURL) {
                            Image(systemName: "arrow.up.right.square")
                                .font(.headline)
                                .frame(width: 44, height: 44)
                                .background(.black.opacity(0.7), in: Circle())
                        }
                        .accessibilityLabel(app.tr("Deschide sursa video"))
                    } else {
                        if viewModel.hasPlaybackSettings {
                            Button { settingsPresented = true } label: {
                                Image(systemName: "slider.horizontal.3")
                                    .font(.headline)
                                    .frame(width: 44, height: 44)
                                    .background(.black.opacity(0.7), in: Circle())
                                    .overlay(Circle().stroke(.white.opacity(0.18)))
                            }
                            .accessibilityLabel(app.tr("Setări de redare"))
                        }
                        if case .native = viewModel.request.source {
                            AirPlayButton().frame(width: 38, height: 38)
                        }
                    }
                }
                .padding(.horizontal, 16)
                .padding(.top, 8)
                Spacer()
            }
            .zIndex(10)

            if let adBreak = viewModel.activeAdBreak {
                AdBreakOverlayView(
                    adBreak: adBreak,
                    ads: adService,
                    onFinished: { viewModel.adBreakFinished() },
                    onClose: { dismiss() }
                )
                .id(adBreak.id)
                .transition(.opacity)
                .zIndex(20)
            }
        }
        .statusBarHidden()
        .onAppear { viewModel.start() }
        .onDisappear { viewModel.stop() }
        .sheet(isPresented: $settingsPresented) {
            PlaybackSettingsSheet(viewModel: viewModel)
                .presentationDetents([.medium, .large])
        }
    }

    /// An iframe cannot be paused for an ad, so it is mounted only once any
    /// pre-roll has finished — otherwise the film would play under the ad.
    @ViewBuilder
    private func embeddedPlayer(url: URL) -> some View {
        if viewModel.contentReleased {
            EmbeddedVideoPlayer(url: url, startPosition: viewModel.request.startPosition) { event, position, duration, watched in
                viewModel.reportEmbedded(event: event, position: position, duration: duration, watched: watched)
            }.ignoresSafeArea()
        } else if viewModel.activeAdBreak == nil {
            ProgressView().tint(.white)
        }
    }

    @ViewBuilder
    private var bunnyPlayer: some View {
        switch viewModel.loadingState {
        case .failed(let message):
            VStack(spacing: 18) {
                Image(systemName: "exclamationmark.triangle.fill")
                    .font(.system(size: 34))
                    .foregroundStyle(FilmotecaTheme.accent)
                Text(app.tr("Video-ul nu a putut porni"))
                    .font(.headline)
                Text(message)
                    .font(.footnote)
                    .foregroundStyle(.secondary)
                    .multilineTextAlignment(.center)
                    .frame(maxWidth: 320)
            }
            .padding(24)
        default:
            ZStack {
                if let player = viewModel.player {
                    SystemVideoPlayer(player: player).ignoresSafeArea()
                }
                if viewModel.loadingState != .ready {
                    VStack(spacing: 18) {
                        ProgressView()
                            .tint(.white)
                        Text(app.tr("Se pregătește redarea securizată…"))
                            .font(.footnote)
                            .foregroundStyle(.secondary)
                    }
                    .padding(24)
                }
            }
        }
    }
}

/// Subtitle, audio, quality and speed controls — the web player has had these
/// for a while; this brings the iOS player to parity.
private struct PlaybackSettingsSheet: View {
    let viewModel: PlayerViewModel

    @Environment(FilmotecaModel.self) private var app
    @Environment(\.dismiss) private var dismiss

    var body: some View {
        NavigationStack {
            Form {
                if !viewModel.subtitleOptions.isEmpty {
                    Section(app.t("subtitles")) {
                        selectionRow(
                            title: app.t("subtitles_off"),
                            isSelected: viewModel.selectedSubtitleID == nil
                        ) { viewModel.selectSubtitle(id: nil) }

                        ForEach(viewModel.subtitleOptions) { option in
                            selectionRow(
                                title: option.title,
                                isSelected: viewModel.selectedSubtitleID == option.id
                            ) { viewModel.selectSubtitle(id: option.id) }
                        }
                    }
                }

                if viewModel.audioOptions.count > 1 {
                    Section(app.t("audio_track")) {
                        ForEach(viewModel.audioOptions) { option in
                            selectionRow(
                                title: option.title,
                                isSelected: viewModel.selectedAudioID == option.id
                            ) { viewModel.selectAudio(id: option.id) }
                        }
                    }
                }

                Section(app.t("quality")) {
                    ForEach(PlaybackQuality.allCases) { option in
                        selectionRow(
                            title: app.t("quality_\(option.rawValue)"),
                            isSelected: viewModel.quality == option
                        ) { viewModel.selectQuality(option) }
                    }
                }

                Section(app.t("playback_speed")) {
                    ForEach(PlayerViewModel.availableSpeeds, id: \.self) { value in
                        selectionRow(
                            title: value == 1.0 ? app.t("speed_normal") : "\(value.formatted(.number.precision(.fractionLength(0...2))))×",
                            isSelected: viewModel.speed == value
                        ) { viewModel.selectSpeed(value) }
                    }
                }

                if viewModel.subtitleOptions.isEmpty && viewModel.audioOptions.count <= 1 {
                    Section {
                        Text(app.t("no_tracks_available"))
                            .font(.footnote)
                            .foregroundStyle(FilmotecaTheme.muted)
                    }
                }
            }
            .scrollContentBackground(.hidden)
            .background(FilmotecaTheme.background)
            .navigationTitle(app.t("playback_settings"))
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .confirmationAction) {
                    Button(app.t("close")) { dismiss() }
                }
            }
        }
    }

    private func selectionRow(title: String, isSelected: Bool, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            HStack {
                Text(title).foregroundStyle(.white)
                Spacer()
                if isSelected {
                    Image(systemName: "checkmark")
                        .font(.subheadline.weight(.semibold))
                        .foregroundStyle(FilmotecaTheme.accent)
                }
            }
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
    }
}

private struct EmbeddedVideoPlayer: UIViewRepresentable {
    let url: URL
    let startPosition: Double
    var onProgress: (String, Double, Double, Double) -> Void

    final class Coordinator: NSObject, WKScriptMessageHandler {
        var onProgress: (String, Double, Double, Double) -> Void
        var position = 0.0
        var duration = 0.0
        var watched = 0.0
        init(_ onProgress: @escaping (String, Double, Double, Double) -> Void) { self.onProgress = onProgress }
        func userContentController(_ controller: WKUserContentController, didReceive message: WKScriptMessage) {
            guard let data = message.body as? [String: Any], let event = data["event"] as? String else { return }
            position = (data["position"] as? Double) ?? 0
            duration = (data["duration"] as? Double) ?? 0
            watched = (data["watched"] as? Double) ?? 0
            onProgress(event, position, duration, watched)
        }
    }

    func makeCoordinator() -> Coordinator { Coordinator(onProgress) }

    func makeUIView(context: Context) -> WKWebView {
        let configuration = WKWebViewConfiguration()
        configuration.userContentController.add(context.coordinator, name: "filmotecaPlayback")
        configuration.allowsInlineMediaPlayback = true
        configuration.mediaTypesRequiringUserActionForPlayback = []

        let webView = WKWebView(frame: .zero, configuration: configuration)
        webView.isOpaque = false
        webView.backgroundColor = .black
        webView.scrollView.backgroundColor = .black
        webView.scrollView.isScrollEnabled = false
        load(url, in: webView)
        return webView
    }

    func updateUIView(_ webView: WKWebView, context: Context) { context.coordinator.onProgress = onProgress }

    static func dismantleUIView(_ webView: WKWebView, coordinator: Coordinator) {
        coordinator.onProgress("stop", coordinator.position, coordinator.duration, coordinator.watched)
        webView.configuration.userContentController.removeScriptMessageHandler(forName: "filmotecaPlayback")
        webView.stopLoading()
        webView.loadHTMLString("", baseURL: nil)
    }

    private func load(_ url: URL, in webView: WKWebView) {
        let escapedURL = url.absoluteString
            .replacingOccurrences(of: "&", with: "&amp;")
            .replacingOccurrences(of: "\"", with: "&quot;")
        let html = """
        <!doctype html>
        <html><head>
        <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
        <style>html,body,iframe{margin:0;width:100%;height:100%;background:#000;border:0;overflow:hidden}</style>
        </head><body>
        <iframe src="\(escapedURL)" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen></iframe>
        <script src="https://assets.mediadelivery.net/playerjs/playerjs-latest.min.js"></script>
        <script>
        let position=0, duration=0, watched=0, playing=false, ready=false;
        function report(event) { window.webkit.messageHandlers.filmotecaPlayback.postMessage({event, position, duration, watched}); }
        setTimeout(() => { if (!ready) report('error'); }, 20000);
        if (window.playerjs) {
          const player = new playerjs.Player(document.querySelector('iframe'));
          player.on('ready', () => { ready=true; if (\(max(0, startPosition)) > 2) player.setCurrentTime(\(max(0, startPosition))); });
          player.on('timeupdate', data => { position=Number(data.seconds)||0; duration=Number(data.duration)||duration; });
          player.on('play', () => { playing=true; report('play'); });
          player.on('pause', () => { playing=false; report('pause'); });
          player.on('ended', () => { playing=false; report('complete'); });
          setInterval(() => { if (playing) { watched+=5; report('heartbeat'); } }, 5000);
        } else report('error');
        </script>
        </body></html>
        """
        webView.loadHTMLString(html, baseURL: FilmotecaTheme.webBaseURL)
    }
}

/// `AVPlayerViewController` instead of SwiftUI's `VideoPlayer`, which can't do Picture in
/// Picture. It also publishes the lock screen / Control Center "Now Playing" controls, using the
/// title the view model puts in the item's `externalMetadata`. Needs the `audio` background mode
/// (Info.plist) and the `.playback` audio session the view model configures.
private struct SystemVideoPlayer: UIViewControllerRepresentable {
    let player: AVPlayer

    func makeUIViewController(context: Context) -> AVPlayerViewController {
        let controller = AVPlayerViewController()
        controller.player = player
        controller.allowsPictureInPicturePlayback = true
        controller.canStartPictureInPictureAutomaticallyFromInline = true
        controller.updatesNowPlayingInfoCenter = true
        controller.entersFullScreenWhenPlaybackBegins = false
        return controller
    }

    func updateUIViewController(_ controller: AVPlayerViewController, context: Context) {
        if controller.player !== player { controller.player = player }
    }
}

private struct AirPlayButton: UIViewRepresentable {
    func makeUIView(context: Context) -> AVRoutePickerView { let view = AVRoutePickerView(); view.tintColor = .white; view.activeTintColor = UIColor(FilmotecaTheme.accent); return view }
    func updateUIView(_ uiView: AVRoutePickerView, context: Context) {}
}
