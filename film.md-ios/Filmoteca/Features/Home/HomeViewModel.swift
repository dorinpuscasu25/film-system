import Foundation
import Observation

@MainActor @Observable
final class HomeViewModel {
    private let catalog: any CatalogRepositoryProtocol
    private let playback: any PlaybackRepositoryProtocol

    var state: LoadableState = .idle
    var response: HomeResponse?
    var continueItems: [ContinueItem] = []
    var heroIndex = 0
    /// Genres that actually have titles, biggest first — feeds the genre chips.
    var genres: [FilterOption] = []
    /// The website's top navigation (admin → menus → header), as links the app can open.
    var menuLinks: [HomeMenuLink] = []

    /// Last home per locale with the curation version it was built from: when the version is
    /// unchanged, home is not downloaded again.
    private static var cache: [LocaleCode: (version: Int, response: HomeResponse)] = [:]

    init(container: AppContainer) {
        catalog = container.catalogRepository
        playback = container.playbackRepository
    }

    func load(locale: LocaleCode, authenticated: Bool, profileID: String?, prefetched: HomeResponse? = nil) async {
        state = .loading
        do {
            if let prefetched { response = prefetched } else { response = try await cachedHome(locale: locale) }
            let menuTask = Task { [catalog] in try? await catalog.headerMenu(locale: locale) }
            let genreTask = Task { [catalog] in try? await catalog.catalog(locale: locale, search: "", type: nil, genre: nil, year: nil, country: nil, access: nil, minRating: nil, sort: nil, taxonomy: nil, page: 1).filters?.genres }
            continueItems = authenticated ? (try? await playback.continueWatching(locale: locale, profileID: profileID)) ?? [] : []
            genres = ((await genreTask.value) ?? []).filter { $0.count > 0 }.sorted { $0.count > $1.count }
            menuLinks = HomeMenuLink.links(from: await menuTask.value)
            heroIndex = 0
            state = .loaded
        } catch {
            state = .failed(message: error.localizedDescription)
        }
    }

    private func cachedHome(locale: LocaleCode) async throws -> HomeResponse {
        let version = try? await catalog.homeVersion()
        if let version, let hit = Self.cache[locale], hit.version == version { return hit.response }
        let fresh = try await catalog.home(locale: locale)
        if let version { Self.cache[locale] = (version, fresh) }
        return fresh
    }

    /// Best-rated titles from the home shelves, ten at most and no repeats.
    func topTen(allowing allows: (Content) -> Bool) -> [Content] {
        guard let response else { return [] }
        let pool = (response.sections ?? []).flatMap(\.items) + response.latest
        var seen = Set<String>()
        let unique = pool.filter { allows($0) && seen.insert($0.slug).inserted }
        return Array(unique.sorted { ($0.imdbRating ?? 0) > ($1.imdbRating ?? 0) }.prefix(10))
    }
}

/// One link of the website's header menu, mapped onto what the app can show.
enum HomeMenuLink: Identifiable, Hashable {
    case catalog(GenreRoute)
    case page(slug: String, title: String)
    case web(URL, title: String)

    var id: String {
        switch self {
        case .catalog(let route): "catalog-\(route.taxonomy?.rawValue ?? "genre")-\(route.value)"
        case .page(let slug, _): "page-\(slug)"
        case .web(let url, _): "web-\(url.absoluteString)"
        }
    }

    var title: String {
        switch self {
        case .catalog(let route): route.label
        case .page(_, let title), .web(_, let title): title
        }
    }

    /// Catalog filters (genre, collection, tag, badge), CMS pages and outside links. Links to
    /// screens the app already has in its tab bar (home, search, account) are left out.
    static func links(from response: PublicMenuResponse?) -> [HomeMenuLink] {
        guard let response else { return [] }
        let webHost = AppConfiguration.current.webBaseURL.host()
        return response.items
            .filter { $0.parentID == nil }
            .sorted { $0.sortOrder == $1.sortOrder ? $0.id < $1.id : $0.sortOrder < $1.sortOrder }
            .compactMap { item in
                let raw = item.resolvedURL.trimmingCharacters(in: .whitespacesAndNewlines)
                guard let components = URLComponents(string: raw) else { return nil }
                if let host = components.host, host != webHost {
                    return components.url.map { .web($0, title: item.label) }
                }
                let segments = components.path.split(separator: "/").map(String.init)
                let query = Dictionary((components.queryItems ?? []).compactMap { item in item.value.map { (item.name, $0) } }, uniquingKeysWith: { first, _ in first })
                if segments.first == "search" || segments.isEmpty {
                    for kind in [CatalogTaxonomyFilter.Kind.collection, .tag, .badge] {
                        if let slug = query[kind.rawValue], !slug.isEmpty {
                            return .catalog(GenreRoute(value: slug, label: item.label, taxonomy: kind))
                        }
                    }
                    if let genre = query["genre"], !genre.isEmpty {
                        return .catalog(GenreRoute(value: genre, label: item.label, index: GenreStyle.index(forName: item.label)))
                    }
                    return nil
                }
                if segments.count == 2, segments[0] == "page" { return .page(slug: segments[1], title: item.label) }
                if segments.count == 1, ["contacte", "politica-de-preturi"].contains(segments[0]) { return .page(slug: segments[0], title: item.label) }
                return nil
            }
    }
}
