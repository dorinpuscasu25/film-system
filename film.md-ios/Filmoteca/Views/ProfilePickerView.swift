import SwiftUI

struct ProfilePickerView: View {
    @Environment(FilmotecaModel.self) private var app
    @State private var viewModel: ProfilePickerViewModel
    @State private var isManaging = false
    @State private var confirmDelete = false

    init(container: AppContainer) {
        _viewModel = State(initialValue: ProfilePickerViewModel(container: container))
    }

    private let colors: [Color] = [FilmotecaTheme.accent, .purple, .blue, .cyan, .orange, .green]

    var body: some View {
        ZStack {
            FilmotecaTheme.background.ignoresSafeArea()
            VStack(spacing: 35) {
                HStack {
                    FilmotecaWordmark()
                    Spacer()
                    Button(isManaging ? app.tr("Gata") : app.tr("Gestionează")) { withAnimation { isManaging.toggle() } }
                        .foregroundStyle(FilmotecaTheme.accent)
                    // Opened on a PIN-protected profile, the picker stays until a profile is entered.
                    if !app.isProfileLocked {
                        Button(app.tr("Închide")) { app.profilePickerPresented = false }.foregroundStyle(.white.opacity(0.7))
                    }
                }
                .padding(.horizontal, 22)
                Spacer()
                Text(app.tr("Cine vizionează?")).font(.largeTitle.bold())
                LazyVGrid(columns: [GridItem(.adaptive(minimum: 120), spacing: 25)], spacing: 28) {
                    ForEach(Array((app.user?.profiles ?? []).enumerated()), id: \.element.id) { index, profile in
                        Button {
                            if isManaging { viewModel.beginEditing(profile) }
                            else { viewModel.select(profile, app: app) }
                        } label: {
                            VStack(spacing: 11) {
                                ZStack {
                                    RoundedRectangle(cornerRadius: 26).fill(LinearGradient(colors: [colors[index % colors.count], colors[(index + 2) % colors.count]], startPoint: .topLeading, endPoint: .bottomTrailing))
                                    Text(profile.avatarLabel ?? String(profile.name.prefix(1))).font(.system(size: 42, weight: .black))
                                    if profile.isKids == true { Text("KIDS").font(.system(size: 9, weight: .black)).padding(6).background(.black.opacity(0.5), in: Capsule()).padding(8).frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .bottomTrailing) }
                                    if profile.hasPin == true {
                                        Image(systemName: "lock.fill")
                                            .font(.system(size: 11, weight: .bold))
                                            .padding(7)
                                            .background(.black.opacity(0.55), in: Circle())
                                            .padding(8)
                                            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topTrailing)
                                            .accessibilityLabel(app.tr("Protejat cu PIN"))
                                    }
                                    if isManaging {
                                        Image(systemName: "pencil")
                                            .padding(10)
                                            .background(.black.opacity(0.65), in: Circle())
                                    }
                                }
                                .frame(width: 112, height: 112)
                                .overlay(RoundedRectangle(cornerRadius: 26).stroke(profile.id == app.activeProfile?.id ? .white : .clear, lineWidth: 3))
                                Text(profile.name).font(.headline).foregroundStyle(.white)
                            }
                        }.buttonStyle(.plain)
                    }
                    if (app.user?.profiles?.count ?? 0) < 3 {
                        Button { viewModel.isCreatePresented = true } label: { VStack(spacing: 11) { RoundedRectangle(cornerRadius: 26).fill(FilmotecaTheme.surface).frame(width: 112, height: 112).overlay { Image(systemName: "plus").font(.largeTitle).foregroundStyle(.white.opacity(0.7)) }.overlay(RoundedRectangle(cornerRadius: 26).stroke(FilmotecaTheme.hairline)); Text(app.tr("Profil nou")).font(.headline).foregroundStyle(.white) } }.buttonStyle(.plain)
                    }
                }.padding(.horizontal, 28)
                Spacer()
            }.padding(.vertical, 22)
        }
        .sheet(item: Binding(get: { viewModel.isEditPresented || viewModel.isCreatePresented ? nil : viewModel.pinRequest }, set: { viewModel.pinRequest = $0 })) { PinPromptSheet(request: $0) }
        .sheet(isPresented: Binding(get: { viewModel.isCreatePresented }, set: { viewModel.isCreatePresented = $0 })) {
            NavigationStack {
                Form { TextField(app.tr("Numele profilului"), text: Binding(get: { viewModel.name }, set: { viewModel.name = $0 })); Toggle(app.tr("Profil pentru copii"), isOn: Binding(get: { viewModel.isKids }, set: { viewModel.isKids = $0 })) }
                    .navigationTitle(app.tr("Profil nou"))
                    .toolbar { ToolbarItem(placement: .cancellationAction) { Button(app.tr("Anulează")) { viewModel.isCreatePresented = false } }; ToolbarItem(placement: .confirmationAction) { Button(app.tr("Creează")) { Task { await viewModel.create(app: app) } }.disabled(viewModel.name.trimmingCharacters(in: .whitespaces).isEmpty) } }
            }
            .presentationDetents([.medium])
            .sheet(item: Binding(get: { viewModel.pinRequest }, set: { viewModel.pinRequest = $0 })) { PinPromptSheet(request: $0) }
        }
        .sheet(isPresented: Binding(get: { viewModel.isEditPresented }, set: { viewModel.isEditPresented = $0 })) {
            NavigationStack {
                Form {
                    TextField(app.tr("Numele profilului"), text: Binding(get: { viewModel.name }, set: { viewModel.name = $0 }))
                    Toggle(app.tr("Profil pentru copii"), isOn: Binding(get: { viewModel.isKids }, set: { viewModel.isKids = $0 }))
                    if viewModel.editingProfile?.isKids != true { pinSection }
                    Section {
                        Button(app.tr("Șterge profilul"), role: .destructive) { confirmDelete = true }
                            .disabled((app.user?.profiles?.count ?? 0) <= 1)
                    } footer: {
                        if (app.user?.profiles?.count ?? 0) <= 1 {
                            Text(app.tr("Contul trebuie să păstreze cel puțin un profil."))
                        }
                    }
                }
                .navigationTitle(app.tr("Editează profilul"))
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) { Button(app.tr("Anulează")) { viewModel.isEditPresented = false } }
                    ToolbarItem(placement: .confirmationAction) {
                        Button(app.tr("Salvează")) { Task { await viewModel.update(app: app) } }
                            .disabled(viewModel.name.trimmingCharacters(in: .whitespaces).isEmpty)
                    }
                }
                .alert(app.tr("Ștergi profilul?"), isPresented: $confirmDelete) {
                    Button(app.tr("Șterge"), role: .destructive) { Task { await viewModel.delete(app: app) } }
                    Button(app.tr("Anulează"), role: .cancel) {}
                } message: {
                    Text(app.tr("Favoritele și progresul asociate profilului vor fi eliminate."))
                }
            }
            .presentationDetents([.large])
            .sheet(item: Binding(get: { viewModel.pinRequest }, set: { viewModel.pinRequest = $0 })) { PinPromptSheet(request: $0) }
        }
    }

    /// Parental PIN of an adult profile: who may open it, and the age limit above which a
    /// title asks for the PIN.
    private var pinSection: some View {
        Section {
            SecureField(
                viewModel.editingProfile?.hasPin == true ? app.tr("PIN nou (opțional)") : app.tr("PIN nou"),
                text: Binding(get: { viewModel.newPin }, set: { viewModel.newPin = String($0.filter(\.isNumber).prefix(6)) })
            )
            .keyboardType(.numberPad)
            SecureField(app.tr("Confirmă PIN-ul"), text: Binding(get: { viewModel.newPinConfirm }, set: { viewModel.newPinConfirm = String($0.filter(\.isNumber).prefix(6)) }))
                .keyboardType(.numberPad)
            Picker(app.tr("Limită de vârstă"), selection: Binding(get: { viewModel.ageLimit ?? "" }, set: { viewModel.ageLimit = $0.isEmpty ? nil : $0 })) {
                Text(app.tr("Fără limită de vârstă")).tag("")
                ForEach(ProfilePickerViewModel.ageLimits, id: \.value) { option in
                    Text(app.tr(option.label)).tag(option.value)
                }
            }
            Button(viewModel.editingProfile?.hasPin == true ? app.tr("Salvează PIN-ul") : app.tr("Activează PIN")) {
                Task { await viewModel.savePin(app: app) }
            }
            if viewModel.editingProfile?.hasPin == true {
                Button(app.tr("Elimină PIN"), role: .destructive) { viewModel.removePin(app: app) }
            }
        } header: {
            Label(app.tr("PIN parental"), systemImage: viewModel.editingProfile?.hasPin == true ? "lock.fill" : "lock.open")
        } footer: {
            VStack(alignment: .leading, spacing: 6) {
                Text(viewModel.editingProfile?.hasPin == true
                     ? app.tr("PIN activ. Lasă câmpurile goale dacă schimbi doar limita de vârstă.")
                     : app.tr("Cu PIN, profilul se deschide doar cu codul (așa copilul rămâne pe profilul KIDS). Opțional, titlurile peste limita de vârstă cer și ele PIN-ul."))
                if let message = viewModel.pinMessage { Text(message).foregroundStyle(.green) }
            }
        }
    }
}
