import SwiftUI

/// What the viewer proved: the parental PIN, or (after "I forgot the PIN") the account password.
enum PinProof {
    case pin(String)
    case password(String)

    var pin: String? { if case .pin(let value) = self { value } else { nil } }
    var password: String? { if case .password(let value) = self { value } else { nil } }
}

/// One request for the parental PIN. `submit` throws to keep the prompt open with its message.
struct PinPromptRequest: Identifiable {
    let id = UUID()
    var title: String
    var message: String
    var submitLabel: String
    var allowsPasswordFallback = false
    let submit: (PinProof) async throws -> Void
    /// Runs once the prompt is gone — for what presents a screen of its own (the player).
    var afterSuccess: (() async -> Void)? = nil
}

extension PinPromptRequest {
    /// A title above the profile's age limit: the PIN unlocks the profile for 30 minutes, then
    /// `retry` runs the refused action again once the prompt is gone.
    @MainActor
    static func unlock(app: FilmotecaModel, profileID: String?, retry: @escaping () async -> Void) -> PinPromptRequest {
        PinPromptRequest(
            title: app.tr("Conținut restricționat"),
            message: app.tr("Acest titlu depășește limita de vârstă a profilului. Introdu PIN-ul pentru a-l debloca 30 de minute."),
            submitLabel: app.tr("Deblochează"),
            submit: { proof in
                guard let id = profileID ?? app.activeProfile?.id else { return }
                do {
                    try await app.container.sessionRepository.unlockProfile(id: id, pin: proof.pin ?? "")
                } catch {
                    throw APIError(status: 403, message: "PIN incorect.")
                }
            },
            afterSuccess: retry
        )
    }

    /// A profile change the API refused without the PIN: `action` runs again with it.
    @MainActor
    static func retrying(app: FilmotecaModel, action: @escaping (String) async throws -> Void) -> PinPromptRequest {
        PinPromptRequest(
            title: app.tr("PIN parental"),
            message: app.tr("Această modificare cere PIN-ul parental al contului."),
            submitLabel: app.tr("Continuă")
        ) { proof in
            do {
                try await action(proof.pin ?? "")
            } catch let error as APIError where error.requiresPin {
                throw APIError(status: 403, message: "PIN incorect.")
            }
        }
    }
}

/// Asks for the parental PIN (4–6 digits), or the account password when the PIN was forgotten.
struct PinPromptSheet: View {
    @Environment(FilmotecaModel.self) private var app
    @Environment(\.dismiss) private var dismiss
    let request: PinPromptRequest
    @State private var pin = ""
    @State private var password = ""
    @State private var usesPassword = false
    @State private var error: String?
    @State private var submitting = false
    @FocusState private var focused: Bool

    var body: some View {
        NavigationStack {
            VStack(alignment: .leading, spacing: 18) {
                HStack(spacing: 12) {
                    Image(systemName: "lock.shield.fill")
                        .font(.title2)
                        .foregroundStyle(.orange)
                        .frame(width: 46, height: 46)
                        .background(.orange.opacity(0.16), in: Circle())
                    Text(request.title).font(.title3.bold())
                }
                Text(usesPassword ? app.tr("Ai uitat PIN-ul? Confirmă cu parola contului.") : request.message)
                    .font(.subheadline)
                    .foregroundStyle(FilmotecaTheme.muted)

                Group {
                    if usesPassword {
                        SecureField(app.tr("Parola contului"), text: $password)
                            .textContentType(.password)
                    } else {
                        SecureField("••••", text: Binding(get: { pin }, set: { pin = String($0.filter(\.isNumber).prefix(6)) }))
                            .keyboardType(.numberPad)
                            .textContentType(.oneTimeCode)
                            .font(.title2.monospacedDigit())
                            .multilineTextAlignment(.center)
                    }
                }
                .focused($focused)
                .padding(14)
                .background(FilmotecaTheme.surface, in: RoundedRectangle(cornerRadius: 14))
                .overlay(RoundedRectangle(cornerRadius: 14).stroke(FilmotecaTheme.hairline))

                if let error { Text(error).font(.footnote).foregroundStyle(.red) }

                if request.allowsPasswordFallback {
                    Button(usesPassword ? app.tr("Folosește PIN-ul") : app.tr("Am uitat PIN-ul")) {
                        usesPassword.toggle()
                        error = nil
                    }
                    .font(.footnote)
                    .foregroundStyle(FilmotecaTheme.muted)
                }

                Button { Task { await submit() } } label: {
                    if submitting { ProgressView().tint(.white) } else { Text(request.submitLabel).frame(maxWidth: .infinity) }
                }
                .buttonStyle(GlassButtonStyle(prominent: true))
                .disabled(submitting)
                Spacer(minLength: 0)
            }
            .padding(22)
            .background(FilmotecaTheme.background)
            .toolbar { ToolbarItem(placement: .cancellationAction) { Button(app.tr("Anulează")) { dismiss() } } }
        }
        .presentationDetents([.medium])
        .onAppear { focused = true }
    }

    private func submit() async {
        if usesPassword, password.isEmpty { error = app.tr("Introdu parola contului."); return }
        if !usesPassword, !(4...6).contains(pin.count) { error = app.tr("PIN-ul trebuie să aibă 4–6 cifre."); return }
        submitting = true
        defer { submitting = false }
        do {
            try await request.submit(usesPassword ? .password(password) : .pin(pin))
            dismiss()
            if let after = request.afterSuccess {
                Task { @MainActor in
                    // Let the sheet finish closing before the next screen is presented.
                    try? await Task.sleep(for: .milliseconds(500))
                    await after()
                }
            }
        } catch {
            self.error = error.localizedDescription
        }
    }
}
