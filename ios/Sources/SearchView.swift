import SwiftUI

struct SearchGroup: Decodable, Identifiable {
    var id: String { group }
    let group: String
    let items: [SearchHit]
    /// More matched than the 25 shown (4.34.0); nil from an older server.
    var capped: Bool?

    /// "Notes (first 25 shown, more match)" when the server cut the group, as the website says it.
    var heading: String { capped == true ? "\(group) (first \(items.count) shown, more match)" : group }
}

struct SearchHit: Decodable, Identifiable {
    let id: Int
    let title: String
    let subtitle: String?
    let clientId: Int?
    /// What `id` is: "client", "note", "referral", "track", and (4.34.0) "goal", "document" or
    /// "invoice" (nil from older servers, whose hits all open the client).
    let kind: String?
    /// The goal's track (4.34.0), which a goal hit opens.
    var trackId: Int?
}

struct SearchResponse: Decodable { let results: [SearchGroup] }

/// What a search result opens (4.44.0), with one navigationDestination on the results.
enum SearchRoute: Hashable {
    case client(Int)
    case referral(Int)
    case track(Int, client: Int)
    case invoice(Int)
}

struct SearchView: View {
    @EnvironmentObject var api: API
    @State private var query: String
    @State private var groups: [SearchGroup] = []
    @State private var searched = false
    @State private var error: String?
    @State private var requestID = UUID()
    #if os(macOS)
    @State private var fieldFocused = false
    #endif

    /// `initialQuery` lets another screen (the voice assistant's "Search for …" link) open
    /// the search already filled in and run.
    init(initialQuery: String = "") {
        _query = State(initialValue: initialQuery)
    }

    var body: some View {
        // 4.44.0: results open only when asked on the Mac (OpeningList), and every kind opens
        // through SearchRoute, so client and note results open there too.
        OpeningList(SearchRoute.self) {
            if let error { ErrorBanner(message: error) }
            if searched && groups.isEmpty && error == nil {
                Text("No results for “\(query)”.").foregroundStyle(Color.secondaryText)
            }
            ScopedForEach("group", groups) { group in
                HeadedSection(group.heading) {
                    ScopedForEach("hit-\(group.id)", group.items) { hit in
                        if let route = route(for: hit) {
                            OpenRow(value: route) { hitRow(hit) }
                        } else {
                            hitRow(hit)
                        }
                    }
                }
            }
        }
        .routeDestination(for: SearchRoute.self) { route in
            switch route {
            case .client(let id): ClientDetailView(clientId: id)
            case .referral(let id): ReferralDetailView(referralId: id)
            case .track(let id, let clientId): TrackByIdView(trackId: id, clientId: clientId)
            case .invoice(let id): InvoicesView(invoiceId: id)
            }
        }
        .navigationTitle("Search")
        #if os(macOS)
        // Focus is in the field when Search opens, and again on Command-F (MacActions.findInSearch).
        .searchable(text: $query, isPresented: $fieldFocused, prompt: "Clients, notes, referrals, tracks, goals")
        .onAppear { DispatchQueue.main.async { fieldFocused = true } }
        .onReceive(MacActions.shared.$findInSearch.dropFirst()) { _ in fieldFocused = true }
        #else
        .searchable(text: $query, placement: .navigationBarDrawer(displayMode: .always),
                    prompt: "Clients, notes, referrals, tracks, goals")
        #endif
        .onSubmit(of: .search) { Task { await run(submitted: true) } }
        .task { if !searched && groups.isEmpty && query.count >= 2 { await run() } }
        .onValueChange(of: query) { newValue in
            let typed = UUID()
            requestID = typed
            groups = []
            searched = false
            error = nil
            // Searches once typing pauses, so results (and their spoken count) don't arrive
            // for every keystroke.
            if newValue.count >= 3 {
                Task {
                    try? await Task.sleep(nanoseconds: 350_000_000)
                    guard requestID == typed, query == newValue else { return }
                    await run()
                }
            }
        }
    }

    /// What a result opens: a referral has no client yet, a track (or a goal's track) opens at
    /// the track itself, an invoice on the Invoices screen alone (4.38.0, T2; shown only without
    /// billing), and anything else with a client opens the client.
    private func route(for hit: SearchHit) -> SearchRoute? {
        if hit.kind == "referral" { return .referral(hit.id) }
        if hit.kind == "track", let clientId = hit.clientId { return .track(hit.id, client: clientId) }
        if hit.kind == "goal", let trackId = hit.trackId, trackId > 0, let clientId = hit.clientId {
            return .track(trackId, client: clientId)
        }
        if hit.kind == "invoice" { return api.can("billing") ? .invoice(hit.id) : nil }
        if let clientId = hit.clientId { return .client(clientId) }
        return nil
    }

    private func hitRow(_ hit: SearchHit) -> some View {
        VStack(alignment: .leading, spacing: 2) {
            Text(hit.title)
            if let subtitle = hit.subtitle, !subtitle.isEmpty {
                Text(subtitle).font(.caption).foregroundStyle(Color.secondaryText)
            }
        }
        // One stop per result, title then details (a hit that opens nothing included).
        .accessibilityElement(children: .combine)
    }

    /// `submitted`: the person pressed Search, so a query too short to send is said, not
    /// silently ignored (typing pauses and the first load stay quiet).
    private func run(submitted: Bool = false) async {
        let q = query
        guard q.count >= 2 else {
            if submitted { showFormError("Enter at least 2 characters to search.", in: &error) }
            return
        }
        let currentRequest = UUID()
        requestID = currentRequest
        error = nil
        do {
            let response: SearchResponse = try await api.call("search", query: ["q": q])
            guard q == query, requestID == currentRequest else { return }
            groups = response.results
            searched = true
            // Focus stays in the search field, so the outcome is spoken.
            let count = response.results.reduce(0) { $0 + $1.items.count }
            announce(count == 0 ? "No results for \(q)." : "\(count) result\(count == 1 ? "" : "s") for \(q).")
        } catch {
            guard q == query, requestID == currentRequest else { return }
            groups = []
            searched = false
            // Said here: the banner is a List row, never drawn (or heard) while scrolled away from.
            showFormError(error.localizedDescription, in: &self.error)
        }
    }
}

/// Opens a track by its id (search results, and 4.36.0 compliance rows). A track comes with its client's record, so that record is
/// loaded and the track picked out of it.
struct TrackByIdView: View {
    @EnvironmentObject var api: API
    let trackId: Int
    let clientId: Int
    @State private var detail: ClientDetail?
    @State private var error: String?

    var body: some View {
        Group {
            if let detail, let track = detail.tracks.first(where: { $0.id == trackId }) {
                TrackDetailView(track: track, clientName: detail.client.name)
            } else if let error {
                List { ErrorBanner(message: error) }
                    .navigationTitle("Track")
            } else {
                ProgressView("Loading track…")
            }
        }
        .task { if detail == nil && error == nil { await load() } }
    }

    private func load() async {
        do {
            let d: ClientDetail = try await api.call("client", query: ["id": String(clientId)])
            if d.tracks.contains(where: { $0.id == trackId }) {
                detail = d
            } else {
                error = "That track was not found. It may have been removed."
            }
        } catch {
            self.error = error.localizedDescription
        }
    }
}
