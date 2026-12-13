import Foundation

@MainActor
final class LiveCatalogRepository: CatalogRepositoryProtocol {
    private let api: APIClient
    init(api: APIClient) { self.api = api }

    func home(locale: LocaleCode) async throws -> HomeResponse { try await api.home(locale: locale) }
    func catalog(
        locale: LocaleCode,
        search: String = "",
        type: String? = nil,
        genre: String? = nil,
        year: String? = nil,
        country: String? = nil,
        access: String? = nil,
        minRating: Double? = nil,
        sort: String? = nil,
        taxonomy: CatalogTaxonomyFilter? = nil,
        page: Int = 1
    ) async throws -> CatalogResponse {
        try await api.catalog(locale: locale, search: search, type: type, genre: genre, year: year, country: country, access: access, minRating: minRating, sort: sort, taxonomy: taxonomy, page: page)
    }
    func homeVersion() async throws -> Int { try await api.homeVersion() }
    func footerMenu(locale: LocaleCode) async throws -> PublicMenuResponse { try await api.footerMenu(locale: locale) }
    func headerMenu(locale: LocaleCode) async throws -> PublicMenuResponse { try await api.headerMenu(locale: locale) }
    func page(slug: String, locale: LocaleCode) async throws -> CmsPage { try await api.page(slug: slug, locale: locale) }
    func content(slug: String, locale: LocaleCode) async throws -> Content { try await api.content(slug: slug, locale: locale) }
    func recommendations(slug: String) async throws -> [RecommendationItem] { try await api.recommendations(slug: slug).items }
    func reviews(slug: String) async throws -> ReviewsResponse { try await api.reviews(slug: slug) }
    func submitReview(slug: String, rating: Int, comment: String, profileID: String?, locale: LocaleCode) async throws {
        _ = try await api.submitReview(slug: slug, rating: rating, comment: comment, profileID: profileID, locale: locale)
    }
    func deleteReview(slug: String, reviewID: String) async throws { _ = try await api.deleteReview(slug: slug, reviewID: reviewID) }
    func reportReview(slug: String, reviewID: String, reason: String) async throws { _ = try await api.reportReview(slug: slug, reviewID: reviewID, reason: reason) }
    func blockUser(userID: String) async throws { _ = try await api.blockUser(userID: userID) }
    func unblockUser(userID: String) async throws { _ = try await api.unblockUser(userID: userID) }
    func blockedUsers() async throws -> [BlockedUser] { try await api.blockedUsers().items }
}

@MainActor
final class LiveSessionRepository: SessionRepositoryProtocol {
    private let api: APIClient
    init(api: APIClient) { self.api = api }
    var hasStoredSession: Bool { KeychainStore.readToken() != nil }

    func login(email: String, password: String) async throws -> LoginResult { try await api.login(email: email, password: password) }
    func verifyLogin(challengeToken: String, code: String) async throws -> LoginResult { try await api.verifyLogin(challengeToken: challengeToken, code: code) }
    func resendLogin(challengeToken: String) async throws -> LoginResult { try await api.resendLogin(challengeToken: challengeToken) }
    func changePasswordOnLogin(challengeToken: String, password: String) async throws -> AuthResponse {
        try await api.changePasswordOnLogin(challengeToken: challengeToken, password: password)
    }
    func register(name: String, email: String, password: String, locale: LocaleCode) async throws -> RegistrationResponse { try await api.register(name: name, email: email, password: password, locale: locale) }
    func verify(email: String, code: String) async throws -> AuthResponse { try await api.verify(email: email, code: code) }
    func resend(email: String) async throws { _ = try await api.resend(email: email) }
    func forgotPassword(email: String) async throws { _ = try await api.forgotPassword(email: email) }
    func resetPassword(email: String, code: String, password: String) async throws {
        _ = try await api.resetPassword(email: email, code: code, password: password)
    }
    func currentUser() async throws -> User { try await api.me().user }
    func account(locale: LocaleCode) async throws -> AccountResponse { try await api.account(locale: locale) }
    func updateAccount(name: String, email: String, locale: LocaleCode) async throws -> User { try await api.updateAccount(name: name, email: email, locale: locale) }
    func updatePassword(currentPassword: String, password: String) async throws { _ = try await api.updatePassword(currentPassword: currentPassword, password: password) }
    func updateBillingAddress(_ address: BillingAddress) async throws -> BillingAddress { try await api.updateBillingAddress(address) }
    func deleteAccount(currentPassword: String, reason: String?) async throws -> AccountDeletionResponse {
        let response = try await api.deleteAccount(currentPassword: currentPassword, reason: reason)
        KeychainStore.deleteToken()
        return response
    }
    func appleIapPacks() async throws -> [AppleIapPack] {
        try await api.appleIapPacks().packs.sorted { $0.sortOrder < $1.sortOrder }
    }

    func redeemAppleIap(signedTransaction: String) async throws -> AppleIapRedeemResponse {
        try await api.redeemAppleIap(signedTransaction: signedTransaction)
    }
    func store(token: String) { KeychainStore.saveToken(token) }
    func favorite(profileID: String, slug: String, add: Bool) async throws { _ = try await api.favorite(profileID: profileID, slug: slug, add: add) }
    func createProfile(name: String, color: String, isKids: Bool, pin: String?) async throws -> ProfileMutationResponse {
        try await api.createProfile(name: name, color: color, isKids: isKids, pin: pin)
    }
    func updateProfile(id: String, name: String, color: String, isKids: Bool, pin: String?) async throws -> ProfileMutationResponse {
        try await api.updateProfile(id: id, name: name, color: color, isKids: isKids, pin: pin)
    }
    func deleteProfile(id: String, pin: String?) async throws -> ProfileMutationResponse { try await api.deleteProfile(id: id, pin: pin) }
    func setProfilePin(id: String, pin: String, maxAgeRating: String?, currentPin: String?, currentPassword: String?) async throws {
        _ = try await api.setProfilePin(id: id, pin: pin, maxAgeRating: maxAgeRating, currentPin: currentPin, currentPassword: currentPassword)
    }
    func clearProfilePin(id: String, pin: String?, currentPassword: String?) async throws {
        _ = try await api.clearProfilePin(id: id, pin: pin, currentPassword: currentPassword)
    }
    func unlockProfile(id: String, pin: String) async throws { try await api.unlockProfile(id: id, pin: pin) }
    func topUpReceipt(topUpID: String) async throws -> URL { try await api.topUpReceipt(topUpID: topUpID) }
    func logout() async { _ = try? await api.logout(); KeychainStore.deleteToken() }
}

@MainActor
final class LivePlaybackRepository: PlaybackRepositoryProtocol {
    private let api: APIClient
    init(api: APIClient) { self.api = api }

    func continueWatching(locale: LocaleCode, profileID: String?) async throws -> [ContinueItem] {
        try await api.continueWatching(locale: locale, profileID: profileID).items
    }
    func purchase(offerID: String, profileID: String?) async throws { _ = try await api.purchase(offerID: offerID, profileID: profileID) }

    func playback(slug: String, episodeID: String?, profileID: String?, locale: LocaleCode) async throws -> PlaybackContext {
        let response = try await api.playback(slug: slug, episodeID: episodeID, profileID: profileID, locale: locale)
        guard let url = URL(string: response.playback.url) else { throw APIError(status: 0, message: "Adresa video nu este validă.") }
        let embedURL = response.playback.embedURL.flatMap(URL.init(string:))
        var token = response.playback.sessionToken
        if token == nil { token = try await api.startPlaybackSession(slug: slug, contentFormatID: response.playback.contentFormatID, profileID: profileID).session.token }
        let tracking = token.map { PlayerTrackingContext(sessionToken: $0, contentID: response.content.id, contentFormatID: response.playback.contentFormatID, episodeID: episodeID) }
        return PlaybackContext(
            title: response.content.title,
            url: url,
            embedURL: embedURL,
            bunnyToken: response.playback.bunnyToken,
            bunnyExpires: response.playback.bunnyExpires,
            startPosition: response.continueWatching?.positionSeconds ?? 0,
            tracking: tracking
        )
    }

    func track(_ context: PlayerTrackingContext, position: Double, duration: Double, watchTimeSeconds: Double, event: String) async throws -> TrackingResponse {
        try await api.track(sessionToken: context.sessionToken, contentID: context.contentID, contentFormatID: context.contentFormatID, episodeID: context.episodeID, position: position, duration: duration, watchTimeSeconds: watchTimeSeconds, event: event)
    }
}

@MainActor
final class LiveDeviceRepository: DeviceRepositoryProtocol {
    private let api: APIClient
    init(api: APIClient) { self.api = api }
    func lookup(code: String) async throws -> DeviceLookup { try await api.lookupDevice(code: code) }
    func authorize(code: String, approve: Bool) async throws -> String { try await api.authorizeDevice(code: code, approve: approve).message }
}
