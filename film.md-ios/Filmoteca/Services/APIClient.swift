import Foundation

struct APIError: LocalizedError {
    let status: Int
    let message: String
    /// The untranslated text the server sent — match on this, never on `message`.
    let serverMessage: String
    /// The API refused because the parental PIN is needed (403 `requires_pin`):
    /// ask for it and retry (or unlock `pinProfileID` first, for a title above its age limit).
    let requiresPin: Bool
    let pinProfileID: String?

    init(status: Int, message: String, requiresPin: Bool = false, pinProfileID: String? = nil) {
        self.status = status
        self.serverMessage = message
        self.message = ServerMessages.localized(message)
        self.requiresPin = requiresPin
        self.pinProfileID = pinProfileID
    }

    var errorDescription: String? { message }
}

/// The API answers auth/account errors in English; show them in the app's language.
/// Reads the locale the same way `FilmotecaModel` persists it.
nonisolated enum ServerMessages {
    private static let table: [String: [LocaleCode: String]] = [
        "Invalid email or password.": [.ro: "Email sau parolă greșită.", .ru: "Неверная почта или пароль.", .en: "Invalid email or password."],
        "Confirm your email with the verification code we sent before logging in.": [.ro: "Confirmă emailul cu codul primit înainte de autentificare.", .ru: "Подтвердите почту кодом из письма, прежде чем войти.", .en: "Confirm your email with the verification code we sent before logging in."],
        "This account is suspended. Contact an administrator.": [.ro: "Acest cont este suspendat. Contactează-ne.", .ru: "Этот аккаунт заблокирован. Свяжитесь с нами.", .en: "This account is suspended. Please contact us."],
        "The email has already been taken.": [.ro: "Există deja un cont cu acest email.", .ru: "Аккаунт с такой почтой уже существует.", .en: "An account with this email already exists."],
        "The given password has appeared in a data leak. Please choose a different password.": [.ro: "Această parolă a apărut într-o scurgere de date. Alege alta.", .ru: "Этот пароль встречался в утечках данных. Выберите другой.", .en: "This password has appeared in a data leak. Please choose a different one."],
        "Unauthenticated.": [.ro: "Sesiunea a expirat. Autentifică-te din nou.", .ru: "Сессия истекла. Войдите снова.", .en: "Your session expired. Please sign in again."],
        "Autentifică-te pentru a continua.": [.ro: "Autentifică-te pentru a continua.", .ru: "Войдите, чтобы продолжить.", .en: "Sign in to continue."],
        "Răspuns invalid de la server.": [.ro: "Răspuns invalid de la server.", .ru: "Некорректный ответ сервера.", .en: "Invalid server response."],
        "Acest titlu nu este disponibil pentru profilul KID.": [.ro: "Acest titlu nu este disponibil pentru profilul KID.", .ru: "Этот фильм недоступен для детского профиля.", .en: "This title isn't available on a kids profile."],
        "Adresa video nu este validă.": [.ro: "Adresa video nu este validă.", .ru: "Некорректный адрес видео.", .en: "The video address is invalid."],
        "Cererea nu a putut fi finalizată.": [.ro: "Cererea nu a putut fi finalizată.", .ru: "Не удалось выполнить запрос.", .en: "The request couldn't be completed."],
        "Acest conținut nu este disponibil în țara ta.": [.ro: "Acest conținut nu este disponibil în țara ta.", .ru: "Этот фильм недоступен в вашей стране.", .en: "This title isn't available in your country."],
        "Acest conținut depășește limita de vârstă permisă pentru profilul copil.": [.ro: "Acest conținut depășește limita de vârstă permisă pentru profilul copil.", .ru: "Этот фильм выше возрастного ограничения детского профиля.", .en: "This title is above the age limit of the kids profile."],
        "Acest titlu depășește limita de vârstă a profilului. Introdu PIN-ul pentru a continua.": [.ro: "Acest titlu depășește limita de vârstă a profilului. Introdu PIN-ul pentru a continua.", .ru: "Этот фильм выше возрастного ограничения профиля. Введите PIN, чтобы продолжить.", .en: "This title is above the profile's age limit. Enter the PIN to continue."],
        "Plățile sunt disponibile numai dintr-un profil pentru adulți.": [.ro: "Plățile sunt disponibile numai dintr-un profil pentru adulți.", .ru: "Оплата доступна только во взрослом профиле.", .en: "Payments are available only from an adult profile."],
        "Este necesar PIN-ul parental.": [.ro: "Este necesar PIN-ul parental.", .ru: "Нужен родительский PIN.", .en: "The parental PIN is needed."],
        "PIN incorect.": [.ro: "PIN incorect.", .ru: "Неверный PIN.", .en: "Wrong PIN."],
        "PIN-ul curent sau parola contului nu este corectă.": [.ro: "PIN-ul curent sau parola contului nu este corectă.", .ru: "Неверный текущий PIN или пароль аккаунта.", .en: "The current PIN or the account password is wrong."],
        "You do not have active access to watch this title.": [.ro: "Nu ai acces activ la acest titlu.", .ru: "У вас нет доступа к этому фильму.", .en: "You don't have access to this title."],
    ]

    static func localized(_ message: String) -> String {
        let locale = LocaleCode(rawValue: UserDefaults.standard.string(forKey: "filmoteca.locale") ?? "ro") ?? .ro
        if let translated = table[message]?[locale] { return translated }
        // Laravel's password rule messages come in a few shapes; fall back to the app's policy text.
        if message.hasPrefix("The password field must") || message.hasPrefix("The password must") {
            switch locale {
            case .ro: return "Parola trebuie să aibă minimum 12 caractere, cu literă mare, literă mică, cifră și simbol."
            case .ru: return "Пароль должен содержать минимум 12 символов: заглавную и строчную буквы, цифру и символ."
            case .en: return "The password needs at least 12 characters, with upper- and lowercase letters, a number and a symbol."
            }
        }
        return message
    }
}

@MainActor
final class APIClient {
    static let shared = APIClient(baseURL: AppConfiguration.current.apiBaseURL)
    private let baseURL: URL
    private let decoder: JSONDecoder = { let value = JSONDecoder(); return value }()
    private let encoder: JSONEncoder = { let value = JSONEncoder(); return value }()

    init(baseURL: URL) {
        self.baseURL = baseURL
    }

    private func request<T: Decodable>(
        _ path: String,
        method: String = "GET",
        query: [URLQueryItem] = [],
        body: (any Encodable)? = nil,
        authenticated: Bool = false,
        attachTokenIfAvailable: Bool = false
    ) async throws -> T {
        var components = URLComponents(url: baseURL.appending(path: path), resolvingAgainstBaseURL: false)!
        components.queryItems = query.isEmpty ? nil : query
        var request = URLRequest(url: components.url!)
        request.httpMethod = method
        request.timeoutInterval = 30
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        request.setValue("Filmoteca-iOS/1.0", forHTTPHeaderField: "User-Agent")
        if let body {
            request.setValue("application/json", forHTTPHeaderField: "Content-Type")
            request.httpBody = try encoder.encode(AnyEncodable(body))
        }
        if authenticated {
            guard let token = KeychainStore.readToken() else { throw APIError(status: 401, message: "Autentifică-te pentru a continua.") }
            request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
        } else if attachTokenIfAvailable, let token = KeychainStore.readToken() {
            // Public endpoint that tailors its answer to a signed-in viewer (e.g. hides blocked users).
            request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
        }
        let (data, response) = try await URLSession.shared.data(for: request)
        guard let http = response as? HTTPURLResponse else { throw APIError(status: 0, message: "Răspuns invalid de la server.") }
        guard (200..<300).contains(http.statusCode) else {
            let payload = try? JSONSerialization.jsonObject(with: data) as? [String: Any]
            let errors = payload?["errors"] as? [String: [String]]
            let message = errors?.values.first?.first ?? (payload?["message"] as? String) ?? "Cererea nu a putut fi finalizată."
            let profileID = (payload?["profile_id"] as? String) ?? (payload?["profile_id"] as? Int).map(String.init)
            throw APIError(status: http.statusCode, message: message, requiresPin: (payload?["requires_pin"] as? Bool) == true, pinProfileID: profileID)
        }
        return try decoder.decode(T.self, from: data)
    }

    func home(locale: LocaleCode) async throws -> HomeResponse {
        try await request("public/home", query: [.init(name: "locale", value: locale.rawValue)])
    }

    /// A number that changes whenever the home curation changes — cheap to ask before reloading home.
    func homeVersion() async throws -> Int {
        struct Version: Decodable { let version: Int }
        let response: Version = try await request("public/home-version")
        return response.version
    }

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
        var query = [URLQueryItem(name: "locale", value: locale.rawValue), .init(name: "page", value: String(page)), .init(name: "page_size", value: "30")]
        if let sort, sort != "default" { query.append(.init(name: "sort", value: sort)) }
        if let taxonomy { query.append(.init(name: taxonomy.kind.rawValue, value: taxonomy.slug)) }
        if !search.isEmpty { query.append(.init(name: "query", value: search)) }
        if let type { query.append(.init(name: "type", value: type)) }
        if let genre { query.append(.init(name: "genre", value: genre)) }
        if let year { query.append(.init(name: "year", value: year)) }
        if let country { query.append(.init(name: "country", value: country)) }
        if let access { query.append(.init(name: "access", value: access)) }
        if let minRating, minRating > 0 { query.append(.init(name: "min_rating", value: String(minRating))) }
        return try await request("public/catalog", query: query)
    }

    func footerMenu(locale: LocaleCode) async throws -> PublicMenuResponse {
        try await request("public/menus/footer", query: [.init(name: "locale", value: locale.rawValue)])
    }

    /// The website's top navigation, managed from the admin like the footer.
    func headerMenu(locale: LocaleCode) async throws -> PublicMenuResponse {
        try await request("public/menus/header", query: [.init(name: "locale", value: locale.rawValue)])
    }

    func page(slug: String, locale: LocaleCode) async throws -> CmsPage {
        try await request("public/pages/\(slug)", query: [.init(name: "locale", value: locale.rawValue)])
    }

    func content(slug: String, locale: LocaleCode) async throws -> Content {
        try await request("public/content/\(slug)", query: [.init(name: "locale", value: locale.rawValue)])
    }

    func reviews(slug: String) async throws -> ReviewsResponse { try await request("public/content/\(slug)/reviews", attachTokenIfAvailable: true) }

    /// Requires auth (`content.watch`) — same requirement web enforces for this endpoint.
    func recommendations(slug: String) async throws -> RecommendationsResponse {
        try await request("storefront/content/\(slug)/recommendations", authenticated: true)
    }

    func login(email: String, password: String) async throws -> LoginResult {
        struct Body: Encodable { let email: String; let password: String; let app = "client" }
        let response: LoginResultResponse = try await request("auth/login", method: "POST", body: Body(email: email, password: password))
        return try response.result()
    }

    func verifyLogin(challengeToken: String, code: String) async throws -> LoginResult {
        struct Body: Encodable { let challenge_token: String; let code: String }
        let response: LoginResultResponse = try await request("auth/login/verify", method: "POST", body: Body(challenge_token: challengeToken, code: code))
        return try response.result()
    }

    func resendLogin(challengeToken: String) async throws -> LoginResult {
        struct Body: Encodable { let challenge_token: String }
        let response: LoginResultResponse = try await request("auth/login/resend", method: "POST", body: Body(challenge_token: challengeToken))
        return try response.result()
    }

    func changePasswordOnLogin(challengeToken: String, password: String) async throws -> AuthResponse {
        struct Body: Encodable { let challenge_token: String; let password: String; let password_confirmation: String }
        return try await request("auth/login/password", method: "POST", body: Body(challenge_token: challengeToken, password: password, password_confirmation: password))
    }

    func register(name: String, email: String, password: String, locale: LocaleCode) async throws -> RegistrationResponse {
        struct Body: Encodable { let name, email, password, password_confirmation, preferred_locale: String }
        return try await request("auth/register", method: "POST", body: Body(name: name, email: email, password: password, password_confirmation: password, preferred_locale: locale.rawValue))
    }

    func verify(email: String, code: String) async throws -> AuthResponse {
        struct Body: Encodable { let email, code: String }
        return try await request("auth/register/verify", method: "POST", body: Body(email: email, code: code))
    }

    func resend(email: String) async throws -> RegistrationResponse {
        struct Body: Encodable { let email: String }
        return try await request("auth/register/resend", method: "POST", body: Body(email: email))
    }

    func forgotPassword(email: String) async throws -> MessageResponse {
        struct Body: Encodable { let email: String }
        return try await request("auth/forgot-password", method: "POST", body: Body(email: email))
    }

    func resetPassword(email: String, code: String, password: String) async throws -> MessageResponse {
        struct Body: Encodable { let email: String; let code: String; let password: String; let password_confirmation: String }
        return try await request(
            "auth/reset-password",
            method: "POST",
            body: Body(email: email, code: code, password: password, password_confirmation: password)
        )
    }

    func me() async throws -> UserResponse { try await request("auth/me", authenticated: true) }
    func account(locale: LocaleCode) async throws -> AccountResponse { try await request("storefront/account", query: [.init(name: "locale", value: locale.rawValue)], authenticated: true) }
    func updateAccount(name: String, email: String, locale: LocaleCode) async throws -> User {
        struct Body: Encodable { let name, email, preferred_locale: String }
        let response: AccountSettingsResponse = try await request(
            "settings/profile",
            method: "PUT",
            body: Body(name: name, email: email, preferred_locale: locale.rawValue),
            authenticated: true
        )
        return response.user
    }
    func updateBillingAddress(_ address: BillingAddress) async throws -> BillingAddress {
        struct Body: Encodable {
            let id: Int?
            let full_name, country_code, city, postal_code, address_line1: String
            let administrative_area, address_line2: String?
        }
        let response: BillingAddressResponse = try await request(
            "storefront/billing-address",
            method: "PUT",
            body: Body(
                id: address.id.flatMap { Int($0.stringValue) },
                full_name: address.fullName,
                country_code: address.countryCode,
                city: address.city,
                postal_code: address.postalCode,
                address_line1: address.addressLine1,
                administrative_area: address.administrativeArea,
                address_line2: address.addressLine2
            ),
            authenticated: true
        )
        return response.billingAddress
    }
    func updatePassword(currentPassword: String, password: String) async throws -> String {
        struct Body: Encodable { let current_password, password, password_confirmation: String }
        let response: MessageResponse = try await request(
            "settings/password",
            method: "PUT",
            body: Body(current_password: currentPassword, password: password, password_confirmation: password),
            authenticated: true
        )
        return response.message
    }
    /// Permanent account deletion, required by App Store Review Guideline 5.1.1(v).
    func deleteAccount(currentPassword: String, reason: String?) async throws -> AccountDeletionResponse {
        struct Body: Encodable { let current_password: String; let reason: String? }
        return try await request(
            "settings/account",
            method: "DELETE",
            body: Body(current_password: currentPassword, reason: reason),
            authenticated: true
        )
    }

    func continueWatching(locale: LocaleCode, profileID: String?) async throws -> ContinueResponse {
        var query = [URLQueryItem(name: "locale", value: locale.rawValue)]
        if let profileID { query.append(.init(name: "account_profile_id", value: profileID)) }
        return try await request("storefront/continue-watching", query: query, authenticated: true)
    }

    func appleIapPacks() async throws -> AppleIapPacksResponse {
        try await request("storefront/wallet/apple-iap/packs", authenticated: true)
    }

    func redeemAppleIap(signedTransaction: String) async throws -> AppleIapRedeemResponse {
        struct Body: Encodable { let signed_transaction: String }
        return try await request(
            "storefront/wallet/apple-iap/redeem",
            method: "POST",
            body: Body(signed_transaction: signedTransaction),
            authenticated: true
        )
    }

    func favorite(profileID: String, slug: String, add: Bool) async throws -> FavoriteResponse {
        try await request("storefront/profiles/\(profileID)/favorites/\(slug)", method: add ? "PUT" : "DELETE", authenticated: true)
    }

    /// `pin`: the parental PIN, sent once the API asked for it (`APIError.requiresPin`).
    func createProfile(name: String, color: String, isKids: Bool, pin: String? = nil) async throws -> ProfileMutationResponse {
        struct Body: Encodable { let name: String; let avatar_color: String; let avatar_label: String; let is_kids: Bool; let pin: String? }
        return try await request("storefront/profiles", method: "POST", body: Body(name: name, avatar_color: color, avatar_label: String(name.prefix(1)).uppercased(), is_kids: isKids, pin: pin), authenticated: true)
    }

    func updateProfile(id: String, name: String, color: String, isKids: Bool, pin: String? = nil) async throws -> ProfileMutationResponse {
        struct Body: Encodable { let name: String; let avatar_color: String; let avatar_label: String; let is_kids: Bool; let pin: String? }
        return try await request("storefront/profiles/\(id)", method: "PATCH", body: Body(name: name, avatar_color: color, avatar_label: String(name.prefix(1)).uppercased(), is_kids: isKids, pin: pin), authenticated: true)
    }

    func deleteProfile(id: String, pin: String? = nil) async throws -> ProfileMutationResponse {
        struct Body: Encodable { let pin: String? }
        return try await request("storefront/profiles/\(id)", method: "DELETE", body: Body(pin: pin), authenticated: true)
    }

    /// Sets or changes the profile's PIN. Changing an existing one takes the old PIN or the account password.
    func setProfilePin(id: String, pin: String, maxAgeRating: String?, currentPin: String?, currentPassword: String?) async throws -> ParentalPinResponse {
        struct Body: Encodable { let pin: String; let max_age_rating: String?; let current_pin: String?; let current_password: String? }
        return try await request(
            "storefront/profiles/\(id)/parental/pin",
            method: "POST",
            body: Body(pin: pin, max_age_rating: maxAgeRating, current_pin: currentPin, current_password: currentPassword),
            authenticated: true
        )
    }

    /// Removes the PIN with that PIN or, when it was forgotten, the account password.
    func clearProfilePin(id: String, pin: String?, currentPassword: String?) async throws -> ParentalPinResponse {
        struct Body: Encodable { let pin: String?; let current_password: String? }
        return try await request("storefront/profiles/\(id)/parental/pin", method: "DELETE", body: Body(pin: pin, current_password: currentPassword), authenticated: true)
    }

    /// Checks the PIN; the server then lets the profile past its age limit for 30 minutes.
    func unlockProfile(id: String, pin: String) async throws {
        struct Body: Encodable { let pin: String }
        let _: ParentalUnlockResponse = try await request("storefront/profiles/\(id)/parental/unlock", method: "POST", body: Body(pin: pin), authenticated: true)
    }

    func purchase(offerID: String, profileID: String?) async throws -> PurchaseResponse {
        struct Body: Encodable { let account_profile_id: String? }
        return try await request("storefront/offers/\(offerID)/purchase", method: "POST", body: Body(account_profile_id: profileID), authenticated: true)
    }

    func playback(slug: String, episodeID: String? = nil, profileID: String? = nil, locale: LocaleCode) async throws -> PlaybackResponse {
        var query = [URLQueryItem(name: "locale", value: locale.rawValue)]
        if let episodeID { query.append(.init(name: "episode_id", value: episodeID)) }
        if let profileID { query.append(.init(name: "account_profile_id", value: profileID)) }
        return try await request("storefront/content/\(slug)/playback", query: query, authenticated: true)
    }

    func startPlaybackSession(slug: String, contentFormatID: Int?, profileID: String?) async throws -> PlaybackSessionResponse {
        struct Body: Encodable { let content_format_id: Int?; let account_profile_id: String?; let device_type = "ios" }
        return try await request("storefront/content/\(slug)/playback/session", method: "POST", body: Body(content_format_id: contentFormatID, account_profile_id: profileID), authenticated: true)
    }

    /// `watchTimeSeconds` must be the cumulative total for the session: the API
    /// stores `max(stored, received)`, so a per-call delta would never grow.
    func track(sessionToken: String, contentID: String, contentFormatID: Int?, episodeID: String?, position: Double, duration: Double, watchTimeSeconds: Double, event: String) async throws -> TrackingResponse {
        struct Body: Encodable { let session_token, content_id: String; let content_format_id: Int?; let episode_id: String?; let position_seconds, duration_seconds, watch_time_seconds: Double; let event_type: String }
        let body = Body(session_token: sessionToken, content_id: contentID, content_format_id: contentFormatID, episode_id: episodeID, position_seconds: position, duration_seconds: duration, watch_time_seconds: max(0, watchTimeSeconds.rounded()), event_type: event)
        return try await request("storefront/tracking/watch-progress", method: "POST", body: body, authenticated: true)
    }

    func submitReview(slug: String, rating: Int, comment: String, profileID: String?, locale: LocaleCode) async throws -> ReviewSubmissionResponse {
        struct Body: Encodable { let rating: Int; let comment: String; let account_profile_id: String?; let locale: String }
        return try await request(
            "storefront/content/\(slug)/reviews",
            method: "POST",
            body: Body(rating: rating, comment: comment, account_profile_id: profileID, locale: locale.rawValue),
            authenticated: true
        )
    }
    func deleteReview(slug: String, reviewID: String) async throws -> ReviewDeletionResponse {
        try await request("storefront/content/\(slug)/reviews/\(reviewID)", method: "DELETE", authenticated: true)
    }
    func reportReview(slug: String, reviewID: String, reason: String) async throws -> ModerationResponse {
        struct Body: Encodable { let reason: String }
        return try await request("storefront/content/\(slug)/reviews/\(reviewID)/report", method: "POST", body: Body(reason: reason), authenticated: true)
    }
    func blockUser(userID: String) async throws -> ModerationResponse {
        try await request("storefront/users/\(userID)/block", method: "POST", authenticated: true)
    }
    func unblockUser(userID: String) async throws -> ModerationResponse {
        try await request("storefront/users/\(userID)/block", method: "DELETE", authenticated: true)
    }
    /// The people whose reviews the viewer blocked, here or on the website.
    func blockedUsers() async throws -> BlockedUsersResponse {
        try await request("storefront/users/blocked", authenticated: true)
    }

    /// The payment receipt (PDF) of a top-up paid on the website, saved to a temporary file.
    func topUpReceipt(topUpID: String) async throws -> URL {
        guard let token = KeychainStore.readToken() else { throw APIError(status: 401, message: "Autentifică-te pentru a continua.") }
        var request = URLRequest(url: baseURL.appending(path: "storefront/wallet/top-ups/\(topUpID)/receipt"))
        request.timeoutInterval = 30
        request.setValue("application/pdf", forHTTPHeaderField: "Accept")
        request.setValue("Filmoteca-iOS/1.0", forHTTPHeaderField: "User-Agent")
        request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
        let (data, response) = try await URLSession.shared.data(for: request)
        guard let http = response as? HTTPURLResponse, (200..<300).contains(http.statusCode) else {
            let payload = try? JSONSerialization.jsonObject(with: data) as? [String: Any]
            throw APIError(status: (response as? HTTPURLResponse)?.statusCode ?? 0, message: (payload?["message"] as? String) ?? "Cererea nu a putut fi finalizată.")
        }
        let disposition = http.value(forHTTPHeaderField: "Content-Disposition") ?? ""
        let name = disposition.components(separatedBy: "filename=").last?
            .trimmingCharacters(in: CharacterSet(charactersIn: "\"; ")) ?? ""
        let fileName = name.hasSuffix(".pdf") ? name : "bon-plata-\(topUpID).pdf"
        let url = FileManager.default.temporaryDirectory.appending(path: fileName)
        try data.write(to: url, options: .atomic)
        return url
    }

    func lookupDevice(code: String) async throws -> DeviceLookup { try await request("device/\(code)", authenticated: true) }
    func authorizeDevice(code: String, approve: Bool) async throws -> MessageResponse {
        struct Body: Encodable { let user_code, action: String }
        return try await request("device/authorize", method: "POST", body: Body(user_code: code, action: approve ? "approve" : "deny"), authenticated: true)
    }

    func logout() async throws -> EmptyResponse { try await request("auth/logout", method: "POST", authenticated: true) }
}

private struct AnyEncodable: Encodable {
    let value: any Encodable
    init(_ value: any Encodable) { self.value = value }
    func encode(to encoder: Encoder) throws { try value.encode(to: encoder) }
}

struct EmptyResponse: Decodable {}

struct ModerationResponse: Decodable {
    let message: String?
    let hidden: Bool?
}
