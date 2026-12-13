import Foundation

@MainActor
protocol CatalogRepositoryProtocol {
    func home(locale: LocaleCode) async throws -> HomeResponse
    func catalog(
        locale: LocaleCode,
        search: String,
        type: String?,
        genre: String?,
        year: String?,
        country: String?,
        access: String?,
        minRating: Double?,
        sort: String?,
        taxonomy: CatalogTaxonomyFilter?,
        page: Int
    ) async throws -> CatalogResponse
    func homeVersion() async throws -> Int
    func footerMenu(locale: LocaleCode) async throws -> PublicMenuResponse
    func headerMenu(locale: LocaleCode) async throws -> PublicMenuResponse
    func page(slug: String, locale: LocaleCode) async throws -> CmsPage
    func content(slug: String, locale: LocaleCode) async throws -> Content
    func recommendations(slug: String) async throws -> [RecommendationItem]
    func reviews(slug: String) async throws -> ReviewsResponse
    func submitReview(slug: String, rating: Int, comment: String, profileID: String?, locale: LocaleCode) async throws
    func deleteReview(slug: String, reviewID: String) async throws
    func reportReview(slug: String, reviewID: String, reason: String) async throws
    func blockUser(userID: String) async throws
    func unblockUser(userID: String) async throws
    func blockedUsers() async throws -> [BlockedUser]
}

@MainActor
protocol SessionRepositoryProtocol {
    var hasStoredSession: Bool { get }
    func login(email: String, password: String) async throws -> LoginResult
    func verifyLogin(challengeToken: String, code: String) async throws -> LoginResult
    func resendLogin(challengeToken: String) async throws -> LoginResult
    func changePasswordOnLogin(challengeToken: String, password: String) async throws -> AuthResponse
    func register(name: String, email: String, password: String, locale: LocaleCode) async throws -> RegistrationResponse
    func verify(email: String, code: String) async throws -> AuthResponse
    func resend(email: String) async throws
    func forgotPassword(email: String) async throws
    func resetPassword(email: String, code: String, password: String) async throws
    func currentUser() async throws -> User
    func account(locale: LocaleCode) async throws -> AccountResponse
    func updateAccount(name: String, email: String, locale: LocaleCode) async throws -> User
    func updatePassword(currentPassword: String, password: String) async throws
    func updateBillingAddress(_ address: BillingAddress) async throws -> BillingAddress
    func deleteAccount(currentPassword: String, reason: String?) async throws -> AccountDeletionResponse
    /// Redeems a StoreKit 2 signed transaction's `jwsRepresentation` for wallet credit.
    func appleIapPacks() async throws -> [AppleIapPack]
    func redeemAppleIap(signedTransaction: String) async throws -> AppleIapRedeemResponse
    func store(token: String)
    func favorite(profileID: String, slug: String, add: Bool) async throws
    func createProfile(name: String, color: String, isKids: Bool, pin: String?) async throws -> ProfileMutationResponse
    func updateProfile(id: String, name: String, color: String, isKids: Bool, pin: String?) async throws -> ProfileMutationResponse
    func deleteProfile(id: String, pin: String?) async throws -> ProfileMutationResponse
    func setProfilePin(id: String, pin: String, maxAgeRating: String?, currentPin: String?, currentPassword: String?) async throws
    func clearProfilePin(id: String, pin: String?, currentPassword: String?) async throws
    func unlockProfile(id: String, pin: String) async throws
    /// Downloads the receipt PDF of a website top-up to a temporary file.
    func topUpReceipt(topUpID: String) async throws -> URL
    func logout() async
}

@MainActor
protocol PlaybackRepositoryProtocol {
    func continueWatching(locale: LocaleCode, profileID: String?) async throws -> [ContinueItem]
    func purchase(offerID: String, profileID: String?) async throws
    func playback(slug: String, episodeID: String?, profileID: String?, locale: LocaleCode) async throws -> PlaybackContext
    func track(_ context: PlayerTrackingContext, position: Double, duration: Double, watchTimeSeconds: Double, event: String) async throws -> TrackingResponse
}

@MainActor
protocol DeviceRepositoryProtocol {
    func lookup(code: String) async throws -> DeviceLookup
    func authorize(code: String, approve: Bool) async throws -> String
}

struct PlaybackContext {
    let title: String
    let url: URL
    let embedURL: URL?
    let bunnyToken: String?
    let bunnyExpires: Int64?
    let startPosition: Double
    let tracking: PlayerTrackingContext?
}

struct PlayerTrackingContext: Sendable {
    let sessionToken: String
    let contentID: String
    let contentFormatID: Int?
    let episodeID: String?
}
