import Foundation
import Observation

@MainActor @Observable
final class AuthViewModel {
    private let session: any SessionRepositoryProtocol
    var mode = 0
    var name = ""
    var email = ""
    var password = ""
    var code = ""
    var pendingEmail: String?
    var state: LoadableState = .idle

    // Two-step sign-in (emailed code, then a new password when required)
    var loginChallenge: LoginChallenge?
    var loginCode = ""
    var newPassword = ""
    var canVerifyLogin: Bool { loginCode.count == 6 }
    var canSubmitNewPassword: Bool { PasswordPolicy.isValid(newPassword) }

    // Password reset
    var resetEmail = ""
    var resetCode = ""
    var resetPassword = ""
    var resetCodeSent = false

    var canRequestReset: Bool { resetEmail.contains("@") && resetEmail.count >= 5 }
    var canConfirmReset: Bool { resetCode.count == 6 && PasswordPolicy.isValid(resetPassword) }

    init(container: AppContainer) { session = container.sessionRepository }

    var canSubmitCredentials: Bool {
        guard !email.isEmpty, !password.isEmpty else { return false }
        return mode == 0 || (PasswordPolicy.isValid(password) && !name.trimmingCharacters(in: .whitespaces).isEmpty)
    }
    var canVerify: Bool { code.count == 6 }

    func sanitizeCode() { code = String(code.filter(\.isNumber).prefix(6)) }

    func submit(locale: LocaleCode) async -> AuthResponse? {
        state = .loading
        do {
            if mode == 0 {
                let result = try await session.login(email: email, password: password)
                return handle(result)
            }
            let response = try await session.register(name: name, email: email, password: password, locale: locale)
            pendingEmail = response.email
            state = .loaded
            return nil
        } catch let error as APIError where mode == 0 && error.status == 403 && error.serverMessage.contains("Confirm your email") {
            // Registered but never confirmed the code (e.g. closed the app) — same as the web:
            // jump straight to the verification step with a fresh code instead of a dead end.
            pendingEmail = email.trimmingCharacters(in: .whitespacesAndNewlines).lowercased()
            code = ""
            try? await session.resend(email: pendingEmail ?? email)
            state = .idle
            return nil
        } catch {
            state = .failed(message: error.localizedDescription)
            return nil
        }
    }

    private func handle(_ result: LoginResult) -> AuthResponse? {
        switch result {
        case .authenticated(let response):
            loginChallenge = nil
            state = .loaded
            return response
        case .challenge(let challenge):
            loginChallenge = challenge
            loginCode = ""
            password = ""
            state = .idle
            return nil
        }
    }

    func sanitizeLoginCode() { loginCode = String(loginCode.filter(\.isNumber).prefix(6)) }

    func verifyLoginCode() async -> AuthResponse? {
        guard let loginChallenge else { return nil }
        state = .loading
        do { return handle(try await session.verifyLogin(challengeToken: loginChallenge.challengeToken, code: loginCode)) }
        catch { state = .failed(message: error.localizedDescription); return nil }
    }

    func resendLoginCode() async {
        guard let loginChallenge else { return }
        do { _ = handle(try await session.resendLogin(challengeToken: loginChallenge.challengeToken)) }
        catch { state = .failed(message: error.localizedDescription) }
    }

    func submitNewPassword() async -> AuthResponse? {
        guard let loginChallenge else { return nil }
        state = .loading
        do {
            let response = try await session.changePasswordOnLogin(challengeToken: loginChallenge.challengeToken, password: newPassword)
            self.loginChallenge = nil
            newPassword = ""
            state = .loaded
            return response
        } catch {
            state = .failed(message: error.localizedDescription)
            return nil
        }
    }

    func cancelLoginChallenge() {
        loginChallenge = nil
        loginCode = ""
        newPassword = ""
        state = .idle
    }

    func verify() async -> AuthResponse? {
        guard let pendingEmail else { return nil }
        state = .loading
        do { let response = try await session.verify(email: pendingEmail, code: code); state = .loaded; return response }
        catch { state = .failed(message: error.localizedDescription); return nil }
    }

    func resend() async {
        guard let pendingEmail else { return }
        do { try await session.resend(email: pendingEmail) }
        catch { state = .failed(message: error.localizedDescription) }
    }

    // MARK: - Password reset

    /// Requests a 6-digit reset code.
    ///
    /// The API answers the same way whether or not the address exists, so the
    /// screen advances regardless — revealing which emails are registered would
    /// be an account-enumeration leak.
    func requestPasswordReset() async -> Bool {
        state = .loading
        do {
            try await session.forgotPassword(email: resetEmail.trimmingCharacters(in: .whitespacesAndNewlines))
            resetCodeSent = true
            state = .loaded
            return true
        } catch {
            state = .failed(message: error.localizedDescription)
            return false
        }
    }

    func confirmPasswordReset() async -> Bool {
        state = .loading
        do {
            try await session.resetPassword(
                email: resetEmail.trimmingCharacters(in: .whitespacesAndNewlines),
                code: resetCode,
                password: resetPassword
            )
            state = .loaded
            return true
        } catch {
            state = .failed(message: error.localizedDescription)
            return false
        }
    }

    func sanitizeResetCode() { resetCode = String(resetCode.filter(\.isNumber).prefix(6)) }

    func preparePasswordReset() {
        resetEmail = email
        resetCode = ""
        resetPassword = ""
        resetCodeSent = false
        state = .idle
    }
}
