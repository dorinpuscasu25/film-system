import SwiftUI

struct ContentDetailView: View {
    @Environment(FilmotecaModel.self) private var app
    @Environment(\.dismiss) private var dismiss
    @Environment(\.openURL) private var openURL
    @State private var viewModel: ContentDetailViewModel
    @State private var reviewPendingDeletion: Review?
    @State private var reviewPendingBlock: Review?
    @State private var moderationNotice: String?
    @State private var autoplay: Bool
    @State private var ambient: Color?

    init(seed: Content, container: AppContainer, autoplay: Bool = false) {
        _viewModel = State(initialValue: ContentDetailViewModel(seed: seed, container: container))
        _autoplay = State(initialValue: autoplay)
    }

    var body: some View {
        Group {
            if let movie = viewModel.content {
                ScrollView(.vertical) {
                    VStack(spacing: 0) {
                        hero(movie)
                        VStack(alignment: .leading, spacing: 25) {
                            if let premiere = movie.premiereEvent { PremiereCountdown(premiere: premiere) }
                            primaryActions(movie)
                            if let tagline = movie.tagline, !tagline.isEmpty { Text(tagline).filmotecaTitle(.title3, weight: .semibold).foregroundStyle(.white.opacity(0.9)) }
                            MovieDescriptionView(movie: movie)
                            facts(movie)
                            if let seasons = movie.seasons, !seasons.isEmpty { episodesSection(movie, seasons: seasons) }
                            peopleSection(app.tr("Distribuție"), people: movie.cast ?? [])
                            peopleSection(app.tr("Echipa"), people: movie.crew ?? [])
                            if let images = movie.previewImages, !images.isEmpty { gallery(images) }
                            reviewsSection(movie)
                        }
                        .frame(maxWidth: .infinity, alignment: .leading)
                        .padding(.horizontal, 18)
                        .padding(.bottom, !viewModel.recommendations.isEmpty && !app.isKidsProfile ? 0 : 45)
                        if !viewModel.recommendations.isEmpty && !app.isKidsProfile {
                            MediaRow(title: app.t("recommended"), items: viewModel.recommendations.map(\.asContent))
                                .padding(.top, 25)
                                .padding(.bottom, 45)
                        }
                    }
                    .frame(maxWidth: .infinity, alignment: .leading)
                }
                .ignoresSafeArea(edges: .top)
                .background { AmbientBackdrop(color: ambient) }
                .task(id: movie.slug) {
                    let color = await ArtworkColorSampler.shared.color(for: URL(string: movie.heroMobileURL ?? movie.heroDesktopURL ?? movie.backdropURL))
                    withAnimation(.easeInOut(duration: 0.8)) { ambient = color }
                }
            } else if let error = viewModel.state.errorMessage { ErrorState(message: error) { Task { await viewModel.load(app: app) } } }
            else { LoadingScreen() }
        }
        .toolbarBackground(.hidden, for: .navigationBar)
        .toolbarColorScheme(.dark, for: .navigationBar)
        .task(id: "\(viewModel.seed.slug)-\(app.locale.rawValue)") {
            await viewModel.load(app: app)
            // Opened from a "Watch" button: go straight to the player (or the sign-in /
            // purchase sheet), once — not again when coming back from the player.
            if autoplay, viewModel.content != nil {
                autoplay = false
                await viewModel.watch(app: app)
            }
        }
        .sheet(isPresented: Binding(get: { viewModel.isPurchasePresented }, set: { viewModel.isPurchasePresented = $0 })) { if let content = viewModel.content { PurchaseSheet(content: content) { offer in try await viewModel.purchase(offer: offer, app: app) } } }
        .sheet(isPresented: Binding(get: { viewModel.isReviewPresented }, set: { viewModel.isReviewPresented = $0 })) { if let content = viewModel.content { ReviewComposer(content: content) { rating, comment in try await viewModel.submitReview(rating: rating, comment: comment, app: app) } } }
        .sheet(item: Binding(get: { viewModel.pinRequest }, set: { viewModel.pinRequest = $0 })) { PinPromptSheet(request: $0) }
        .fullScreenCover(item: Binding(get: { viewModel.playerRequest }, set: { viewModel.playerRequest = $0 })) { PlayerView(request: $0, container: app.container, accountProfileID: app.activeProfile?.id) }
        .alert(
            app.tr("Ștergi recenzia?"),
            isPresented: Binding(
                get: { reviewPendingDeletion != nil },
                set: { if !$0 { reviewPendingDeletion = nil } }
            ),
            presenting: reviewPendingDeletion
        ) { review in
            Button(app.tr("Șterge"), role: .destructive) {
                Task {
                    do { try await viewModel.deleteReview(review) }
                    catch { app.globalError = error.localizedDescription }
                    reviewPendingDeletion = nil
                }
            }
            Button(app.tr("Anulează"), role: .cancel) { reviewPendingDeletion = nil }
        } message: { _ in
            Text(app.tr("Recenzia va fi eliminată definitiv."))
        }
        .alert(
            app.tr("Blochezi acest utilizator?"),
            isPresented: Binding(get: { reviewPendingBlock != nil }, set: { if !$0 { reviewPendingBlock = nil } }),
            presenting: reviewPendingBlock
        ) { review in
            Button(app.tr("Blochează"), role: .destructive) {
                Task {
                    do {
                        try await viewModel.blockAuthor(of: review)
                        moderationNotice = app.tr("Utilizatorul a fost blocat. Nu îi vei mai vedea recenziile.")
                    } catch {
                        app.globalError = error.localizedDescription
                    }
                    reviewPendingBlock = nil
                }
            }
            Button(app.tr("Anulează"), role: .cancel) { reviewPendingBlock = nil }
        } message: { review in
            Text(app.tr("Nu vei mai vedea recenziile lui {0} în aplicație.", review.userName))
        }
        .alert(app.tr("Gata"), isPresented: Binding(get: { moderationNotice != nil }, set: { if !$0 { moderationNotice = nil } })) {
            Button("OK") { moderationNotice = nil }
        } message: {
            Text(moderationNotice ?? "")
        }
    }

    private func hero(_ movie: Content) -> some View {
        GeometryReader { geometry in
            ZStack(alignment: .bottomLeading) {
                ZStack {
                    RemoteImage(url: URL(string: movie.heroMobileURL ?? movie.heroDesktopURL ?? movie.backdropURL))
                        .frame(width: geometry.size.width, height: 560)
                        .clipped()
                    LinearGradient(colors: [.black.opacity(0.3), .clear, .black.opacity(0.6)], startPoint: .top, endPoint: .bottom)
                }
                .frame(width: geometry.size.width, height: 560)
                .mask(LinearGradient(stops: [.init(color: .black, location: 0), .init(color: .black, location: 0.6), .init(color: .clear, location: 1)], startPoint: .top, endPoint: .bottom))
                .visualEffect { view, proxy in
                    let minY = proxy.frame(in: .scrollView).minY
                    return view
                        .scaleEffect(minY > 0 ? 1 + minY / 480 : 1, anchor: .bottom)
                        .offset(y: minY > 0 ? 0 : -minY * 0.4)
                }
                VStack(alignment: .leading, spacing: 11) {
                    if !movie.taxonomyBadges.isEmpty {
                        HStack(spacing: 6) {
                            ForEach(movie.taxonomyBadges, id: \.self) { badge in
                                Text((badge.label ?? "").uppercased()).font(.caption2.weight(.black)).tracking(1.6).foregroundStyle(.white).padding(.horizontal, 9).padding(.vertical, 5).background(TaxonomyBadgeStyle.fill(badge), in: Capsule())
                            }
                        }
                    }
                    Text(movie.title).font(.system(size: 39, weight: .black, design: .serif)).lineLimit(3).shadow(radius: 8)
                    if let original = movie.originalTitle, original != movie.title { Text(original).font(.subheadline).italic().foregroundStyle(FilmotecaTheme.muted) }
                    HStack(spacing: 9) {
                        if let rating = movie.imdbRating, rating > 0 { Label("\(rating, specifier: "%.1f")", systemImage: "star.fill").font(.caption.weight(.heavy)).foregroundStyle(.black).padding(.horizontal, 8).padding(.vertical, 4).background(FilmotecaTheme.goldGradient, in: Capsule()) }
                        Text(movie.metadataWithoutType)
                    }.font(.caption.weight(.semibold)).foregroundStyle(.white.opacity(0.8))
                    ScrollView(.horizontal, showsIndicators: false) {
                        HStack {
                            // The type chip opens every title of that type; each genre chip every title of that genre.
                            ForEach(movie.typeRoute.map { [$0] } ?? [], id: \.value) { route in
                                NavigationLink(value: route) {
                                    HStack(spacing: 4) {
                                        Image(systemName: "film").font(.system(size: 10, weight: .heavy))
                                        Text(route.label)
                                        Image(systemName: "chevron.right").font(.system(size: 9, weight: .heavy)).opacity(0.7)
                                    }
                                    .font(.caption.weight(.bold)).foregroundStyle(.white)
                                    .padding(.horizontal, 11).padding(.vertical, 6)
                                    .background(.white.opacity(0.14), in: Capsule())
                                    .overlay(Capsule().stroke(.white.opacity(0.3)))
                                }
                                .buttonStyle(PressableCardStyle())
                            }
                            ForEach(movie.genreRoutes, id: \.value) { route in
                                NavigationLink(value: route) {
                                    HStack(spacing: 4) {
                                        Text(route.label)
                                        Image(systemName: "chevron.right").font(.system(size: 9, weight: .heavy)).opacity(0.7)
                                    }
                                    .font(.caption.weight(.bold)).foregroundStyle(.white)
                                    .padding(.horizontal, 11).padding(.vertical, 6)
                                    .background(GenreStyle.gradient(hex: route.color, index: route.index).opacity(0.85), in: Capsule())
                                    .overlay(Capsule().stroke(.white.opacity(0.2)))
                                }
                                .buttonStyle(PressableCardStyle())
                            }
                        }
                    }
                }
                .frame(maxWidth: .infinity, alignment: .leading)
                .padding(.horizontal, 18)
                .padding(.bottom, 24)
            }
            .frame(width: geometry.size.width, height: 560)
            .background(alignment: .bottom) {
                Ellipse()
                    .fill((ambient ?? FilmotecaTheme.accent).opacity(0.45))
                    .frame(width: 520, height: 280)
                    .blur(radius: 90)
                    .offset(x: -30, y: 60)
            }
        }
        .frame(height: 560)
        // Not clipped: the glow bleeds into the page and the artwork stretches on pull-down.
        .zIndex(-1)
    }

    private func primaryActions(_ movie: Content) -> some View {
        VStack(spacing: 13) {
            Button { Task { await viewModel.watch(app: app) } } label: { Label(watchLabel(movie), systemImage: "play.fill").frame(maxWidth: .infinity) }.buttonStyle(GlassButtonStyle(prominent: true))
            HStack(spacing: 0) {
                actionButton(app.favorites.contains(movie.slug) ? app.tr("În lista mea") : app.tr("Lista mea"), icon: app.favorites.contains(movie.slug) ? "checkmark" : "plus") { Task { await app.toggleFavorite(movie.slug) } }
                actionButton(app.tr("Trailer"), icon: "play.circle") { viewModel.playTrailer() }
                ShareLink(item: FilmotecaTheme.webBaseURL.appending(path: "movie/\(movie.slug)"), subject: Text(movie.title)) { VStack(spacing: 7) { Image(systemName: "square.and.arrow.up").font(.title3); Text(app.tr("Distribuie")).font(.caption) }.frame(maxWidth: .infinity).foregroundStyle(.white) }
                actionButton(app.tr("Recenzie"), icon: "star.bubble") { guard app.isAuthenticated else { app.authPresented = true; return }; viewModel.isReviewPresented = true }
            }
        }
    }

    private func actionButton(_ title: String, icon: String, action: @escaping () -> Void) -> some View { Button(action: action) { VStack(spacing: 7) { Image(systemName: icon).font(.title3); Text(title).font(.caption).lineLimit(1) }.frame(maxWidth: .infinity) }.buttonStyle(.plain) }

    private func watchLabel(_ movie: Content) -> String {
        if hasAccess(movie) || movie.isFree == true { return app.t("watch") }
        return movie.price > 0 ? app.tr("Cumpără acces de la {0}", "\(movie.price.formatted(.number.precision(.fractionLength(0...2)))) \(movie.currency ?? "MDL")") : app.t("watch")
    }

    private func facts(_ movie: Content) -> some View {
        VStack(alignment: .leading, spacing: 13) {
            Text(app.tr("Detalii")).filmotecaTitle(.title3)
            fact(app.tr("Țara"), movie.countryNames?.joined(separator: ", ") ?? movie.countryName)
            fact(app.tr("Audio"), movie.audioLocales?.map { $0.uppercased() }.joined(separator: ", "))
            fact(app.tr("Subtitrări"), movie.subtitleLocales?.map { $0.uppercased() }.joined(separator: ", "))
            fact(app.tr("Tip"), movie.typeLabel ?? movie.type.capitalized)
        }.padding(17).background(FilmotecaTheme.surface, in: RoundedRectangle(cornerRadius: 17))
    }

    private func fact(_ label: String, _ value: String?) -> some View { Group { if let value, !value.isEmpty { HStack(alignment: .top) { Text(label).foregroundStyle(FilmotecaTheme.muted).frame(width: 90, alignment: .leading); Text(value); Spacer() }.font(.subheadline) } } }

    private func episodesSection(_ movie: Content, seasons: [Season]) -> some View {
        VStack(alignment: .leading, spacing: 15) {
            HStack { Text(app.tr("Episoade")).filmotecaTitle(.title3); Spacer(); Picker(app.tr("Sezon"), selection: Binding(get: { viewModel.selectedSeason }, set: { viewModel.selectedSeason = $0 })) { ForEach(seasons.indices, id: \.self) { Text(seasons[$0].title ?? app.tr("Sezonul {0}", "\(seasons[$0].seasonNumber)")).tag($0) } }.pickerStyle(.menu).tint(.white) }
            if seasons.indices.contains(viewModel.selectedSeason) { ForEach(seasons[viewModel.selectedSeason].episodes) { episode in
                Button { Task { await viewModel.watch(app: app, episodeID: episode.id) } } label: {
                    HStack(spacing: 13) {
                        ZStack { RemoteImage(url: URL(string: episode.thumbnailURL ?? episode.backdropURL ?? movie.backdropURL)); Image(systemName: "play.fill").font(.caption).padding(10).background(.black.opacity(0.55), in: Circle()) }.frame(width: 128, height: 76).clipShape(RoundedRectangle(cornerRadius: 10))
                        VStack(alignment: .leading, spacing: 5) { Text("\(episode.episodeNumber). \(episode.title)").font(.subheadline.bold()).lineLimit(2); if let minutes = episode.runtimeMinutes { Text("\(minutes) min").font(.caption).foregroundStyle(FilmotecaTheme.muted) }; Text(episode.description ?? "").font(.caption2).foregroundStyle(FilmotecaTheme.muted).lineLimit(2) }
                    }.foregroundStyle(.white)
                }.buttonStyle(.plain)
            } }
        }
    }

    @ViewBuilder private func peopleSection(_ title: String, people: [Person]) -> some View {
        if !people.isEmpty { VStack(alignment: .leading, spacing: 14) { Text(title).filmotecaTitle(.title3); ScrollView(.horizontal, showsIndicators: false) { HStack(spacing: 15) { ForEach(people) { person in VStack(spacing: 8) { RemoteImage(url: URL(string: person.avatarURL ?? "")).frame(width: 76, height: 76).clipShape(Circle()); Text(person.name).font(.caption.bold()).lineLimit(1); Text(person.role ?? person.job ?? "").font(.caption2).foregroundStyle(FilmotecaTheme.muted).lineLimit(1) }.frame(width: 92) } } } } }
    }

    private func gallery(_ images: [String]) -> some View { VStack(alignment: .leading, spacing: 14) { Text(app.tr("Galerie")).filmotecaTitle(.title3); ScrollView(.horizontal, showsIndicators: false) { HStack(spacing: 10) { ForEach(images, id: \.self) { RemoteImage(url: URL(string: $0)).frame(width: 230, height: 135).clipShape(RoundedRectangle(cornerRadius: 12)) } } } } }

    /// Guideline 1.2: anyone can report a review or block its author, straight from the review.
    private func moderationMenu(for review: Review) -> some View {
        Menu {
            Menu {
                ForEach(Self.reportReasons, id: \.value) { reason in
                    Button(app.tr(reason.label)) { report(review, reason: reason.value) }
                }
            } label: {
                Label(app.tr("Raportează recenzia"), systemImage: "flag")
            }
            Button(role: .destructive) {
                guard app.isAuthenticated else { app.authPresented = true; return }
                reviewPendingBlock = review
            } label: {
                Label(app.tr("Blochează utilizatorul"), systemImage: "hand.raised")
            }
        } label: {
            Image(systemName: "ellipsis")
                .font(.subheadline.weight(.bold))
                .foregroundStyle(FilmotecaTheme.muted)
                .frame(width: 32, height: 32)
                .contentShape(Rectangle())
        }
        .accessibilityLabel(app.tr("Opțiuni recenzie"))
    }

    private static let reportReasons: [(value: String, label: String)] = [
        ("offensive", "Conținut ofensator sau abuziv"),
        ("spam", "Spam sau reclamă"),
        ("spoiler", "Dezvăluie finalul (spoiler)"),
        ("other", "Alt motiv"),
    ]

    private func report(_ review: Review, reason: String) {
        guard app.isAuthenticated else { app.authPresented = true; return }
        Task {
            do {
                try await viewModel.reportReview(review, reason: reason)
                moderationNotice = app.tr("Mulțumim! Recenzia a fost ascunsă pentru tine, iar echipa noastră o verifică în 24 de ore.")
            } catch {
                app.globalError = error.localizedDescription
            }
        }
    }

    private func reviewsSection(_ movie: Content) -> some View {
        VStack(alignment: .leading, spacing: 15) {
            HStack { Text(app.tr("Recenzii")).filmotecaTitle(.title3); Spacer(); if let summary = viewModel.reviews?.summary { Label("\(summary.averageRating, specifier: "%.1f")", systemImage: "star.fill").foregroundStyle(FilmotecaTheme.gold); Text("(\(summary.count))").foregroundStyle(FilmotecaTheme.muted) } }
            if viewModel.visibleReviews.isEmpty {
                Text(app.tr("Fii primul care scrie o recenzie.")).font(.subheadline).foregroundStyle(FilmotecaTheme.muted)
            }
            ForEach(viewModel.visibleReviews) { review in
                VStack(alignment: .leading, spacing: 8) {
                    HStack {
                        Text(review.userAvatar).frame(width: 32, height: 32).background(FilmotecaTheme.elevated, in: Circle())
                        Text(review.userName).font(.subheadline.bold())
                        Spacer()
                        Text(String(repeating: "★", count: review.rating)).font(.caption).foregroundStyle(FilmotecaTheme.gold)
                        if review.userID?.stringValue == app.user?.id {
                            Button(role: .destructive) { reviewPendingDeletion = review } label: {
                                Image(systemName: "trash")
                                    .font(.subheadline)
                                    .foregroundStyle(.red)
                                    .padding(7)
                                    .background(.red.opacity(0.12), in: Circle())
                            }
                            .buttonStyle(.plain)
                            .accessibilityLabel(app.tr("Șterge recenzia"))
                        } else {
                            moderationMenu(for: review)
                        }
                    }
                    Text(review.comment).font(.subheadline).foregroundStyle(.white.opacity(0.78))
                }
                .padding(14)
                .background(FilmotecaTheme.surface, in: RoundedRectangle(cornerRadius: 14))
            }
            Button {
                guard app.isAuthenticated else { app.authPresented = true; return }
                viewModel.isReviewPresented = true
            } label: {
                Label(viewModel.reviews?.items.isEmpty != false ? app.tr("Scrie prima recenzie") : app.tr("Scrie o recenzie"), systemImage: "square.and.pencil")
                    .frame(maxWidth: .infinity)
            }
            .buttonStyle(GlassButtonStyle())
        }
    }

    private func hasAccess(_ movie: Content) -> Bool { viewModel.hasAccess(app: app) }
}

private struct PurchaseSheet: View {
    @Environment(FilmotecaModel.self) private var app
    let content: Content
    let performPurchase: (Offer) async throws -> Void
    @State private var selected: Offer?
    @State private var purchasing = false
    @State private var error: String?
    @State private var topUpPresented = false
    @State private var purchaseAfterTopUp = false
    @State private var pinRequest: PinPromptRequest?

    var body: some View {
        NavigationStack {
            ScrollView {
                VStack(alignment: .leading, spacing: 22) {
                    HStack(spacing: 14) {
                        RemoteImage(url: content.poster).frame(width: 75, height: 108).clipShape(RoundedRectangle(cornerRadius: 10))
                        VStack(alignment: .leading, spacing: 5) {
                            Text(content.title).filmotecaTitle(.title3)
                            Text(app.tr("Alege opțiunea de vizionare și calitatea")).foregroundStyle(FilmotecaTheme.muted)
                        }
                    }

                    if app.isKidsProfile {
                        kidsNotice
                    } else {
                    if selected?.offerType == "rental" || (selected == nil && content.purchaseOffers.contains(where: { $0.offerType == "rental" })) {
                        VStack(alignment: .leading, spacing: 8) {
                            Text(app.tr("Cumpără acum. Privește când vrei.")).font(.headline).foregroundStyle(FilmotecaTheme.accent)
                            Text(app.tr("Ai 30 de zile de la cumpărare să începi filmul. Perioada aleasă începe la prima redare efectivă, nu la cumpărare sau la vizionarea trailerului.")).font(.subheadline).foregroundStyle(FilmotecaTheme.muted)
                        }.padding().background(.white.opacity(0.05), in: RoundedRectangle(cornerRadius: 12))
                    }
                    // Most expensive first (7 days before 2 days): the bigger price anchors the
                    // choice, and each duration gets its own colour so the blocks read at a glance.
                    ForEach(Array(offerGroups.enumerated()), id: \.element.id) { index, group in
                        let tint = PurchaseOfferGroup.tint(at: index)
                        VStack(alignment: .leading, spacing: 10) {
                            Label(group.label.uppercased(), systemImage: group.isLifetime ? "infinity" : "calendar")
                                .font(.subheadline.weight(.black))
                                .tracking(1.4)
                                .foregroundStyle(tint.text)
                                .padding(.horizontal, 12).padding(.vertical, 7)
                                .background(tint.fill, in: Capsule())
                            ForEach(group.offers) { offer in
                                offerButton(offer, tint: tint.fill)
                            }
                        }
                    }

                    HStack {
                        Label(app.tr("Sold portofel"), systemImage: "wallet.pass")
                            .font(.subheadline)
                            .foregroundStyle(FilmotecaTheme.muted)
                        Spacer()
                        Text("\(app.balance.formatted(.number.precision(.fractionLength(2)))) \(app.currency)")
                            .font(.subheadline.bold())
                            .foregroundStyle(app.balance >= (selected?.priceAmount ?? 0) ? .green : .orange)
                    }

                    if let selected, app.balance < selected.priceAmount {
                        Label(
                            app.t("topup_shortfall").replacingOccurrences(of: "%@", with: price(selected, amount: selected.priceAmount - app.balance)),
                            systemImage: "exclamationmark.circle.fill"
                        )
                        .font(.footnote.weight(.semibold))
                        .foregroundStyle(.orange)
                        Button { topUpPresented = true } label: {
                            Label(app.t("topup_and_watch"), systemImage: "creditcard.fill")
                                .frame(maxWidth: .infinity)
                        }
                        .buttonStyle(GlassButtonStyle(prominent: true))
                        .disabled(purchasing)
                    } else {
                        Button { Task { await purchase() } } label: {
                            if purchasing {
                                ProgressView().tint(.white)
                            } else if let selected {
                                Text(app.tr("Confirmă cumpărarea – {0}", price(selected)))
                            } else {
                                Text(app.tr("Selectează o opțiune"))
                            }
                        }
                        .buttonStyle(GlassButtonStyle(prominent: true))
                        .disabled(selected == nil || purchasing)
                    }

                    if let error { Text(error).font(.footnote).foregroundStyle(.red) }
                    Text(app.tr("Plata accesului este efectuată din soldul existent. Alimentarea poate fi inițiată direct din aplicație."))
                        .font(.caption2)
                        .foregroundStyle(.tertiary)
                    }
                }
                .padding(20)
            }
            .background(FilmotecaTheme.background)
            .navigationTitle(app.tr("Acces la film"))
            .navigationBarTitleDisplayMode(.inline)
        }
        .presentationDetents([.large])
        .onAppear { selected = offerGroups.first?.offers.first }
        .sheet(item: $pinRequest) { PinPromptSheet(request: $0) }
        .sheet(isPresented: $topUpPresented, onDismiss: resumeAfterTopUp) {
            CreditPackSheet(
                requiredAmount: selected.map { max(0, $0.priceAmount - app.balance) },
                onFunded: { purchaseAfterTopUp = true }
            )
        }
    }

    /// The viewer topped up from this sheet to buy `selected`: finish that
    /// purchase straight away — it also starts playback — instead of making
    /// them find and press the confirm button again.
    private func resumeAfterTopUp() {
        let shouldPurchase = purchaseAfterTopUp
        purchaseAfterTopUp = false
        Task {
            await app.refreshAccount()
            guard shouldPurchase, let selected, app.balance >= selected.priceAmount else { return }
            await purchase()
        }
    }

    private var offerGroups: [PurchaseOfferGroup] {
        let grouped = Dictionary(grouping: content.purchaseOffers) { offer in
            switch offer.offerType.lowercased() {
            case "rental", "rent": return "hours-\(offer.accessHours)"
            case "lifetime", "purchase", "buy": return "lifetime"
            case "free": return "free"
            default: return "\(offer.offerType)-\(offer.rentalDays ?? 0)"
            }
        }

        // Highest price first, in the groups and inside each group.
        return grouped.map { key, offers in
            PurchaseOfferGroup(id: key, label: offers[0].durationLabel, offers: offers.sorted {
                if $0.priceAmount == $1.priceAmount { return $0.qualityLabel < $1.qualityLabel }
                return $0.priceAmount > $1.priceAmount
            })
        }
        .sorted {
            let lhs = $0.offers.first?.priceAmount ?? 0
            let rhs = $1.offers.first?.priceAmount ?? 0
            if lhs != rhs { return lhs > rhs }
            return $0.durationRank > $1.durationRank
        }
    }

    private func offerButton(_ offer: Offer, tint: Color) -> some View {
        let isSelected = selected?.id == offer.id
        // A plan's colour wins over the group tint, so the same plan looks the same on every film (as on the website).
        let planColor = offer.plan?.color.flatMap(Color.init(hex:))
        let tint = planColor ?? tint
        return Button { selected = offer } label: {
            HStack(spacing: 14) {
                VStack(alignment: .leading, spacing: 4) {
                    if let plan = offer.plan, !plan.name.trimmingCharacters(in: .whitespaces).isEmpty {
                        Text(plan.name).font(.title2.weight(.black)).foregroundStyle(Self.planTextColor(plan.color))
                        Text(offer.qualityLabel)
                            .font(.caption.weight(.semibold)).foregroundStyle(.white.opacity(0.85))
                            .padding(.horizontal, 9).padding(.vertical, 3)
                            .background(.white.opacity(0.1), in: Capsule())
                            .overlay(Capsule().stroke(.white.opacity(0.25)))
                    } else {
                        Text(offer.qualityLabel).font(.title3.bold())
                    }
                    Text(price(offer)).font(.headline).foregroundStyle(.white.opacity(0.85))
                }
                Spacer()
                Image(systemName: isSelected ? "checkmark.circle.fill" : "circle")
                    .font(.title3)
                    .foregroundStyle(isSelected ? tint : .secondary)
            }
            .padding(16)
            .padding(.leading, 6)
            .background(FilmotecaTheme.surface)
            .overlay(alignment: .leading) { tint.frame(width: 6) }
            .clipShape(RoundedRectangle(cornerRadius: 15))
            .overlay(RoundedRectangle(cornerRadius: 15).stroke(isSelected ? tint : FilmotecaTheme.hairline, lineWidth: isSelected ? 2 : 1))
        }
        .buttonStyle(.plain)
    }

    /// The plan's colour for its name, or white when the colour is too dark to read on the sheet (the website's rule).
    private static func planTextColor(_ hex: String?) -> Color {
        guard let hex, hex.count == 7, hex.hasPrefix("#"), let value = Int(hex.dropFirst(), radix: 16) else { return .white }
        let r = Double((value >> 16) & 0xFF), g = Double((value >> 8) & 0xFF), b = Double(value & 0xFF)
        return (0.299 * r + 0.587 * g + 0.114 * b) / 255 < 0.35 ? .white : (Color(hex: hex) ?? .white)
    }

    private func price(_ offer: Offer, amount: Double? = nil) -> String {
        "\(offer.currency) \((amount ?? offer.priceAmount).formatted(.number.precision(.fractionLength(2))))"
    }

    /// Same rule as the website: buying and paying happen only on an adult profile.
    private var kidsNotice: some View {
        VStack(alignment: .leading, spacing: 10) {
            Label(app.tr("Profil pentru copii"), systemImage: "figure.and.child.holdinghands")
                .font(.headline)
            Text(app.tr("Cumpărările se fac doar dintr-un profil pentru adulți. Cere unui părinte să schimbe profilul din Cont."))
                .font(.subheadline)
                .foregroundStyle(FilmotecaTheme.muted)
        }
        .padding(16)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(FilmotecaTheme.surface, in: RoundedRectangle(cornerRadius: 16))
    }

    private func purchase() async {
        guard let selected else { return }
        purchasing = true
        defer { purchasing = false }
        do {
            try await performPurchase(selected)
        } catch let error as APIError where error.requiresPin {
            // Above the profile's age limit: the PIN unlocks it, then the purchase runs again.
            pinRequest = .unlock(app: app, profileID: error.pinProfileID) { await purchase() }
        } catch {
            self.error = error.localizedDescription
        }
    }
}

private struct PurchaseOfferGroup: Identifiable {
    let id: String
    let label: String
    let offers: [Offer]

    var isLifetime: Bool { id == "lifetime" }
    /// Longer access ranks higher when two groups cost the same.
    var durationRank: Int { isLifetime ? Int.max : offers.first?.accessHours ?? 0 }

    /// One colour per duration block, in display order: gold for the top (most expensive),
    /// brand red next, then green.
    static func tint(at index: Int) -> (fill: Color, text: Color) {
        switch index {
        case 0: (FilmotecaTheme.gold, .black)
        case 1: (FilmotecaTheme.accent, .white)
        case 2: (FilmotecaTheme.mint, .black)
        default: (Color.white.opacity(0.85), .black)
        }
    }
}

private struct ReviewComposer: View {
    @Environment(FilmotecaModel.self) private var app
    @Environment(\.dismiss) private var dismiss
    let content: Content
    let submitReview: (Int, String) async throws -> Void
    @State private var rating = 5
    @State private var comment = ""
    @State private var sending = false
    @State private var error: String?
    var body: some View {
        NavigationStack { VStack(spacing: 22) { Text(content.title).filmotecaTitle(.title2); HStack { ForEach(1...5, id: \.self) { value in Button { rating = value } label: { Image(systemName: value <= rating ? "star.fill" : "star").font(.title).foregroundStyle(FilmotecaTheme.gold) } } }; TextEditor(text: $comment).frame(minHeight: 150).padding(8).scrollContentBackground(.hidden).background(FilmotecaTheme.surface, in: RoundedRectangle(cornerRadius: 14)); if let error { Text(error).foregroundStyle(.red).font(.footnote) }; Button(app.tr("Publică recenzia")) { Task { await submit() } }.buttonStyle(GlassButtonStyle(prominent: true)).disabled(comment.trimmingCharacters(in: .whitespacesAndNewlines).count < 3 || sending); Spacer() }.padding(20).background(FilmotecaTheme.background).navigationTitle(app.tr("Recenzie")).navigationBarTitleDisplayMode(.inline).toolbar { ToolbarItem(placement: .cancellationAction) { Button(app.tr("Anulează")) { dismiss() } } } }.presentationDetents([.large])
    }
    private func submit() async { sending = true; defer { sending = false }; do { try await submitReview(rating, comment); dismiss() } catch { self.error = error.localizedDescription } }
}


/// Mirrors the web `PremiereCountdown`: ticks every second until `starts_at`, then shows
/// "live now" until `ends_at` (if any), and disappears once the premiere is over.
private struct PremiereCountdown: View {
    @Environment(FilmotecaModel.self) private var app
    let premiere: Premiere

    var body: some View {
        if let start = Self.date(premiere.startsAt) {
            let end = premiere.endsAt.flatMap(Self.date)
            TimelineView(.periodic(from: .now, by: 1)) { context in
                let now = context.date
                if now < start {
                    countdown(remaining: start.timeIntervalSince(now))
                } else if end.map({ now < $0 }) ?? false {
                    Label(app.tr("În direct acum"), systemImage: "dot.radiowaves.left.and.right")
                        .font(.caption.weight(.bold))
                        .padding(.horizontal, 12).padding(.vertical, 7)
                        .foregroundStyle(.green)
                        .background(.green.opacity(0.18), in: Capsule())
                }
            }
        }
    }

    private func countdown(remaining: TimeInterval) -> some View {
        let total = Int(remaining)
        let parts = [
            (total / 86_400, app.tr("zile")),
            (total % 86_400 / 3_600, app.tr("ore")),
            (total % 3_600 / 60, "min"),
            (total % 60, app.tr("sec")),
        ]
        return VStack(alignment: .leading, spacing: 10) {
            Text(premiere.title).font(.caption).foregroundStyle(FilmotecaTheme.muted)
            Text(app.tr("Premieră în").uppercased()).font(.caption2.weight(.black)).tracking(1.4).foregroundStyle(FilmotecaTheme.accent)
            HStack(spacing: 0) {
                ForEach(parts.indices, id: \.self) { index in
                    VStack(spacing: 2) {
                        Text(String(format: "%02d", parts[index].0)).font(.system(size: 30, weight: .bold, design: .rounded)).monospacedDigit()
                        Text(parts[index].1.uppercased()).font(.system(size: 10, weight: .semibold)).foregroundStyle(FilmotecaTheme.muted)
                    }
                    .frame(maxWidth: .infinity)
                }
            }
        }
        .padding(16)
        .background(FilmotecaTheme.surface, in: RoundedRectangle(cornerRadius: 17))
        .overlay(RoundedRectangle(cornerRadius: 17).stroke(FilmotecaTheme.hairline))
    }

    private static func date(_ value: String) -> Date? {
        let formatter = ISO8601DateFormatter()
        formatter.formatOptions = [.withInternetDateTime, .withFractionalSeconds]
        if let date = formatter.date(from: value) { return date }
        formatter.formatOptions = [.withInternetDateTime]
        return formatter.date(from: value)
    }
}

/// The description, with a "Read the description in" switch when the title has texts in extra
/// languages (beyond ro/ru/en). A missing field falls back to the text in the app language.
private struct MovieDescriptionView: View {
    @Environment(FilmotecaModel.self) private var app
    let movie: Content
    @State private var selectedLocale: String?

    private var translations: [ExtraTranslation] {
        (movie.extraTranslations ?? []).filter { !$0.locale.trimmingCharacters(in: .whitespaces).isEmpty }
    }

    var body: some View {
        let selected = translations.first { $0.locale == selectedLocale }
        let text = [selected?.description, selected?.shortDescription].compactMap { $0 }.first { !$0.isEmpty }
            ?? movie.description ?? movie.shortDescription ?? ""

        VStack(alignment: .leading, spacing: 10) {
            if !translations.isEmpty {
                Text(app.tr("Citește descrierea în:")).font(.caption.weight(.semibold)).foregroundStyle(FilmotecaTheme.muted)
                ScrollView(.horizontal, showsIndicators: false) {
                    HStack(spacing: 8) {
                        languageButton(app.locale.title, isActive: selected == nil) { selectedLocale = nil }
                        ForEach(translations, id: \.locale) { translation in
                            languageButton(translation.label ?? translation.locale.uppercased(), isActive: selected?.locale == translation.locale) {
                                selectedLocale = translation.locale
                            }
                        }
                    }
                }
            }
            if let title = selected?.title, !title.isEmpty {
                Text(title).font(.title3.weight(.bold)).foregroundStyle(.white)
            }
            if let tagline = selected?.tagline, !tagline.isEmpty {
                Text(tagline).font(.subheadline).italic().foregroundStyle(FilmotecaTheme.muted)
            }
            Text(text).font(.body).foregroundStyle(.white.opacity(0.78)).lineSpacing(4)
        }
        .onChange(of: movie.slug) { selectedLocale = nil }
    }

    private func languageButton(_ label: String, isActive: Bool, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            Text(label).font(.caption.weight(.semibold))
                .foregroundStyle(isActive ? .white : FilmotecaTheme.muted)
                .padding(.horizontal, 12).padding(.vertical, 6)
                .background(isActive ? AnyShapeStyle(FilmotecaTheme.accent.opacity(0.22)) : AnyShapeStyle(Color.clear), in: Capsule())
                .overlay(Capsule().stroke(isActive ? FilmotecaTheme.accent : Color.white.opacity(0.18)))
        }
        .buttonStyle(.plain)
        .accessibilityAddTraits(isActive ? .isSelected : [])
    }
}
