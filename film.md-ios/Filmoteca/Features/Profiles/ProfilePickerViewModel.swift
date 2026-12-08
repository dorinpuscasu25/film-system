import Foundation
import Observation

@MainActor @Observable
final class ProfilePickerViewModel {
    private let session: any SessionRepositoryProtocol
    var name = ""
    var isKids = false
    var isCreatePresented = false
    var isEditPresented = false
    var editingProfile: Profile?
    var state: LoadableState = .idle
    /// The parental PIN prompt on screen, if any.
    var pinRequest: PinPromptRequest?

    // Parental PIN of the profile being edited.
    var newPin = ""
    var newPinConfirm = ""
    /// `nil` = no age limit; otherwise one of `ageLimits`.
    var ageLimit: String?
    var pinMessage: String?

    /// Age limits a parent can put on an adult profile; titles above it ask for the PIN.
    static let ageLimits: [(value: String, label: String)] = [
        ("AG", "AG — toate vârstele"),
        ("A.P.-12", "A.P.-12 — sub 12 ani cu acordul părinților"),
        ("N-15", "N-15 — interzis sub 15 ani"),
        ("I.M.-18", "I.M.-18 — interzis sub 18 ani"),
    ]

    init(container: AppContainer) { session = container.sessionRepository }

    /// A PIN-protected profile opens only with its PIN — the way a child stays on the kids profile.
    func select(_ profile: Profile, app: FilmotecaModel) {
        guard profile.hasPin == true, profile.id != app.activeProfile?.id || app.isProfileLocked else {
            app.selectProfile(profile)
            return
        }
        pinRequest = PinPromptRequest(
            title: app.tr("Profilul „{0}” e protejat", profile.name),
            message: app.tr("Introdu PIN-ul acestui profil ca să intri."),
            submitLabel: app.tr("Intră în profil")
        ) { [session] proof in
            do {
                try await session.unlockProfile(id: profile.id, pin: proof.pin ?? "")
            } catch {
                throw APIError(status: 403, message: "PIN incorect.")
            }
            app.selectProfile(profile)
        }
    }

    func create(app: FilmotecaModel) async {
        await runWithPin(app: app) { [self] pin in
            let response = try await session.createProfile(name: name, color: "from-red-500 to-purple-600", isKids: isKids, pin: pin)
            applyProfiles(response.profiles, app: app)
            name = ""; isKids = false; isCreatePresented = false
        }
    }

    func beginEditing(_ profile: Profile) {
        editingProfile = profile
        name = profile.name
        isKids = profile.isKids == true
        newPin = ""
        newPinConfirm = ""
        ageLimit = profile.maxAgeRating
        pinMessage = nil
        isEditPresented = true
    }

    func update(app: FilmotecaModel) async {
        guard let editingProfile else { return }
        await runWithPin(app: app) { [self] pin in
            let response = try await session.updateProfile(id: editingProfile.id, name: name, color: editingProfile.avatarColor ?? "from-red-500 to-purple-600", isKids: isKids, pin: pin)
            applyProfiles(response.profiles, app: app)
            finishEditing()
        }
    }

    func delete(app: FilmotecaModel) async {
        guard let editingProfile else { return }
        await runWithPin(app: app) { [self] pin in
            let response = try await session.deleteProfile(id: editingProfile.id, pin: pin)
            applyProfiles(response.profiles, app: app)
            finishEditing()
        }
    }

    /// Turns the PIN on, or changes it (and/or the age limit) — a change takes the current PIN first.
    func savePin(app: FilmotecaModel) async {
        guard let profile = editingProfile else { return }
        pinMessage = nil
        if !newPin.isEmpty, !(4...6).contains(newPin.count) { app.globalError = app.tr("PIN-ul trebuie să aibă 4–6 cifre."); return }
        if newPin != newPinConfirm { app.globalError = app.tr("Cele două PIN-uri nu coincid."); return }

        if profile.hasPin != true {
            guard !newPin.isEmpty else { app.globalError = app.tr("PIN-ul trebuie să aibă 4–6 cifre."); return }
            do {
                try await session.setProfilePin(id: profile.id, pin: newPin, maxAgeRating: ageLimit, currentPin: nil, currentPassword: nil)
                await pinSaved(app: app, message: app.tr("PIN-ul a fost salvat."))
            } catch {
                app.globalError = error.localizedDescription
            }
            return
        }

        let replacement = newPin
        let limit = ageLimit
        pinRequest = PinPromptRequest(
            title: app.tr("PIN parental"),
            message: app.tr("Introdu PIN-ul curent ca să salvezi modificarea."),
            submitLabel: app.tr("Salvează"),
            allowsPasswordFallback: true
        ) { [self] proof in
            guard let pin = replacement.isEmpty ? proof.pin : replacement else {
                throw APIError(status: 422, message: app.tr("Introdu PIN-ul nou."))
            }
            try await session.setProfilePin(id: profile.id, pin: pin, maxAgeRating: limit, currentPin: proof.pin, currentPassword: proof.password)
            await pinSaved(app: app, message: app.tr("PIN-ul a fost salvat."))
        }
    }

    func removePin(app: FilmotecaModel) {
        guard let profile = editingProfile else { return }
        pinMessage = nil
        pinRequest = PinPromptRequest(
            title: app.tr("Elimină PIN"),
            message: app.tr("Introdu PIN-ul ca să-l elimini."),
            submitLabel: app.tr("Elimină PIN"),
            allowsPasswordFallback: true
        ) { [self] proof in
            try await session.clearProfilePin(id: profile.id, pin: proof.pin, currentPassword: proof.password)
            ageLimit = nil
            await pinSaved(app: app, message: app.tr("PIN-ul a fost eliminat."))
        }
    }

    /// Runs a profile change; when the API asks for the parental PIN, prompts and runs it again with it.
    private func runWithPin(app: FilmotecaModel, _ action: @escaping (String?) async throws -> Void) async {
        state = .loading
        do {
            try await action(nil)
            state = .loaded
        } catch let error as APIError where error.requiresPin {
            state = .loaded
            pinRequest = .retrying(app: app) { pin in try await action(pin) }
        } catch {
            state = .failed(message: error.localizedDescription)
            app.globalError = error.localizedDescription
        }
    }

    private func pinSaved(app: FilmotecaModel, message: String) async {
        newPin = ""
        newPinConfirm = ""
        if let user = try? await session.currentUser() {
            app.applyUser(user)
            editingProfile = user.profiles?.first { $0.id == editingProfile?.id } ?? editingProfile
        }
        pinMessage = message
    }

    private func finishEditing() {
        editingProfile = nil
        name = ""
        isKids = false
        isEditPresented = false
    }

    private func applyProfiles(_ profiles: [Profile], app: FilmotecaModel) {
        guard let user = app.user else { return }
        app.applyUser(User(
            idValue: user.idValue,
            name: user.name,
            email: user.email,
            preferredLocale: user.preferredLocale,
            wallet: user.wallet,
            profiles: profiles
        ))
    }
}
