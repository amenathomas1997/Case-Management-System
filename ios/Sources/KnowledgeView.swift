import SwiftUI

struct KBArticleRow: Decodable, Identifiable {
    let id: Int; let title: String; let category: String?; let isPublic: Bool; let updatedAt: String
    /// 4.45.0: who wrote it, on the list's row when the server's list sends it.
    let author: String?
    private enum CodingKeys: String, CodingKey { case id, title, category, isPublic, updatedAt, author }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        title = (try? c.decode(String.self, forKey: .title)) ?? ""
        category = try? c.decodeIfPresent(String.self, forKey: .category)
        // A tinyint column arrives as 0/1 unless the server casts it; accept either.
        isPublic = (try? c.decode(Bool.self, forKey: .isPublic))
            ?? (try? c.decode(Int.self, forKey: .isPublic)).map { $0 != 0 } ?? false
        updatedAt = (try? c.decode(String.self, forKey: .updatedAt)) ?? ""
        author = (try? c.decodeIfPresent(String.self, forKey: .author)) ?? nil
    }
}
struct KBArticlesResponse: Decodable { let articles: [KBArticleRow] }
struct KBArticle: Decodable {
    let id: Int; let title: String; let category: String?; let body: String?
    let isPublic: Bool; let author: String?; let updatedAt: String
    private enum CodingKeys: String, CodingKey { case id, title, category, body, isPublic, author, updatedAt }
    // Tolerant decode: is_public is a tinyint column (0/1 on the wire unless the server casts
    // it), and a strict Bool made every article fail to open. Only the id is required.
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        title = (try? c.decode(String.self, forKey: .title)) ?? ""
        category = try? c.decodeIfPresent(String.self, forKey: .category)
        body = try? c.decodeIfPresent(String.self, forKey: .body)
        isPublic = (try? c.decode(Bool.self, forKey: .isPublic))
            ?? (try? c.decode(Int.self, forKey: .isPublic)).map { $0 != 0 } ?? false
        author = try? c.decodeIfPresent(String.self, forKey: .author)
        updatedAt = (try? c.decode(String.self, forKey: .updatedAt)) ?? ""
    }
}
struct KBArticleResponse: Decodable { let article: KBArticle }

struct KnowledgeView: View {
    @EnvironmentObject var api: API
    @State private var articles: [KBArticleRow] = []
    @State private var query = ""
    /// The search the list on screen came from ("" = every article), set only once it loaded.
    @State private var shownQuery: String?
    /// The search of the newest request sent, answered or not ("" = every article).
    @State private var requestedQuery = ""
    @State private var loadSeq = 0
    @State private var error: String?
    @State private var editing: KBArticle?
    @State private var showNew = false
    /// A sheet's success message, announced once the sheet has gone (see announceAfterDismiss).
    @State private var sheetResult: String?

    var body: some View {
        // 4.44.0: on the Mac an article opens on Return or VO-Space, not when arrowed onto.
        OpeningList(KnowledgeRoute.self) {
            if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
            // 4.37.0 (S26): kb.php offers the assistant from the list.
            if api.aiHas("kb") {
                OpenRow(value: KnowledgeRoute.ask) { Label("Ask the knowledge base", systemImage: "book.closed") }
            }
            if let shownQuery, articles.isEmpty {
                // The 7:1 secondary-text colour (system secondary is about 3.4:1).
                Text(shownQuery.isEmpty ? "No articles yet." : "No articles match your search.").foregroundStyle(Color.secondaryText)
            } else if shownQuery == nil && error == nil {
                ProgressView("Loading articles…")
            }
            ScopedForEach("article", articles) { a in
                OpenRow(value: KnowledgeRoute.article(a.id)) {
                    VStack(alignment: .leading, spacing: 2) {
                        Text(a.title).font(.body.weight(.semibold))
                        // 4.45.0: kb.php's line on the row too: "<category> · updated <date> · <author>".
                        let meta = kbMeta(category: a.category, updated: a.updatedAt, author: a.author)
                        if !meta.isEmpty { Text(meta).font(.caption).foregroundStyle(Color.secondaryText) }
                        if a.isPublic { Text("Shared with clients").font(.caption2.bold()).foregroundStyle(Color.brandTeal) }
                    }
                }
            }
        }
        .routeDestination(for: KnowledgeRoute.self) { route in
            switch route {
            case .ask: KBAskView()
            case .article(let id): KBDetailView(id: id, onChanged: { Task { await load() } })
            }
        }
        .navigationTitle("Knowledge base")
        .searchable(text: $query, prompt: "Search articles")
        .onSubmit(of: .search) { Task { await load(announceResult: true) } }
        // Clearing the field or tapping Cancel goes back to every article. Compared with the
        // newest search sent (not the last one answered), so clearing while a search is still
        // loading starts a full reload that supersedes it.
        .onValueChange(of: query) { if $0.isEmpty && requestedQuery != "" { Task { await load() } } }
        .screenRefreshable { await load() }
        .task { await load() }
        .toolbar {
            if api.can("templates") {
                ToolbarItem(placement: .primaryAction) { Button { showNew = true } label: { Image(systemName: "plus") }.accessibilityLabel("Add article").macHelp("Add article") }
            }
        }
        #if os(macOS)
        // File › Add Article (Command-N) while the list is in front (4.45.0, MC9).
        .macNewCommand("Add Article", enabled: api.can("templates")) { showNew = true }
        #endif
        .sheet(isPresented: $showNew, onDismiss: announceSheetResult) {
            KBEditSheet(article: nil) { _ in sheetResult = "Article saved."; Task { await load() } }
        }
    }

    private func announceSheetResult() {
        if let message = sheetResult { announceAfterDismiss(message) }
        sheetResult = nil
    }

    /// announceResult: only a search the user runs says how many articles it found; a reload
    /// (back from an article, pull to refresh, after an edit) updates the list quietly, so it
    /// does not talk over VoiceOver or the detail screen's own "Article saved."
    private func load(announceResult: Bool = false) async {
        // Only the newest request may fill the list: an older search answering late must not
        // replace the results of the one the user ran (or cleared) after it.
        loadSeq += 1
        let mine = loadSeq
        let q = query
        requestedQuery = q
        do {
            error = nil
            let resp: KBArticlesResponse = try await api.call("kb_articles", query: q.isEmpty ? [:] : ["q": q])
            guard mine == loadSeq else { return }
            articles = resp.articles
            shownQuery = q
            // A search only swaps the list below the field: say how it went (not for the full
            // list, which is what every visit shows).
            if announceResult && !q.isEmpty {
                announce(articles.isEmpty ? "No articles match your search." : "\(articles.count) article\(articles.count == 1 ? "" : "s") found.")
            }
        } catch {
            guard mine == loadSeq else { return }
            showFormError(error.localizedDescription, in: &self.error)
        }
    }
}

struct KBDetailView: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let id: Int
    let onChanged: () -> Void
    @State private var article: KBArticle?
    @State private var error: String?
    @State private var editing = false
    @State private var deleted = false
    @State private var saved = false

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 12) {
                if let error { ErrorBanner(message: error) }
                if let a = article {
                    Text(a.title).font(.title2.bold())
                        .accessibilityAddTraits(.isHeader)
                    // kb.php's line: "<category> · updated <date> · <author>", then "Shared with clients".
                    VStack(alignment: .leading, spacing: 2) {
                        Text(kbMeta(category: a.category, updated: a.updatedAt, author: a.author)).font(.caption).foregroundStyle(Color.secondaryText)
                        if a.isPublic { Text("Shared with clients").font(.caption.bold()).foregroundStyle(Color.brandTeal) }
                    }
                    .accessibilityElement(children: .combine)
                    // One element per paragraph, heading or list item, read as the website
                    // reads it ("## " a section heading, "- " or "1. " a list item), so
                    // VoiceOver can move through a long article by heading or a piece at a time.
                    ForEach(Array(kbBlocks(a.body ?? "").enumerated()), id: \.offset) { _, b in
                        switch b {
                        case .heading(let t):
                            Text(t).font(.headline).padding(.top, 4)
                                .accessibilityAddTraits(.isHeader)
                        case .item(let marker, let t):
                            HStack(alignment: .firstTextBaseline, spacing: 6) {
                                Text(marker).font(.body)
                                Text(t).font(.body)
                            }
                            .accessibilityElement(children: .combine)
                        case .paragraph(let t):
                            Text(t).font(.body)
                        }
                    }
                } else if error == nil {
                    ProgressView("Loading article…")
                }
            }
            .readingText()   // 4.45.0 (IP16)
            .padding()
        }
        .navigationTitle(article?.title ?? "Article")
        .navigationBarTitleDisplayMode(.inline)
        .task { await load() }
        .toolbar {
            if api.can("templates"), article != nil {
                ToolbarItem(placement: .primaryAction) {
                    Button("Edit") { editing = true }
                        .accessibilityLabel("Edit article").accessibilityInputLabels(["Edit", "Edit article"])   // named for the Buttons rotor and Voice Control (4.45.0, IP22)
                }
            }
        }
        // After a delete there is nothing left to show (re-fetching the id only answers
        // "Not found."), so leave the article once the sheet has closed and refresh the list.
        // The result is announced once the sheet has gone (a message posted while it is still
        // open is cut off when it closes).
        .sheet(isPresented: $editing, onDismiss: {
            if deleted { dismiss(); announceAfterDismiss("Article deleted.") }
            else if saved { saved = false; announceAfterDismiss("Article saved.") }
        }) {
            if let a = article {
                KBEditSheet(article: a) { wasDeleted in
                    if wasDeleted { deleted = true; onChanged() } else { saved = true; Task { await load(); onChanged() } }
                }
            }
        }
    }

    private func load() async {
        do { error = nil; let r: KBArticleResponse = try await api.call("kb_article", query: ["id": String(id)]); article = r.article }
        catch { self.error = error.localizedDescription }
    }
}

struct KBEditSheet: View {
    /// kb.php's editor hint, inside the label (4.37.0, S26).
    static let bodyLabel = "Article (plain text; blank lines separate paragraphs; start a line with ## for a heading, - for a bullet, 1. for a numbered step; up to 60,000 characters)"
    @EnvironmentObject var api: API
    /// Sent as idem_key (4.28.0), so a retry after a lost reply does not save it twice.
    @State private var idem = IdemKey()
    @Environment(\.dismiss) private var dismiss
    let article: KBArticle?
    /// Called after a successful save (false) or delete (true).
    let onDone: (_ deleted: Bool) -> Void

    @State private var title = ""
    @State private var category = ""
    @State private var body_ = ""
    @State private var isPublic = false
    @State private var busy = false
    @State private var error: String?
    @State private var confirmingDelete = false
    @State private var confirmingDiscard = false
    /// The values the sheet opened with, so only real edits ask before they are discarded.
    @State private var initial: [String] = ["", "", ""]
    @State private var initialPublic = false
    @State private var filled = false

    private var hasChanges: Bool { [title, category, body_] != initial || isPublic != initialPublic }

    var body: some View {
        RoutedStack {
            // The error banner is the form's first row; it is scrolled into view and given
            // VoiceOver focus when a problem is reported (see ErrorFocusForm).
            ErrorFocusForm(inNavigationStack: true, error: error, title: article == nil ? "New article" : "Edit article") {
                // Visible names that stay once the fields are filled (as they are when editing).
                CaptionedField(label: "Title (required)", text: $title, errorName: "Title")
                CaptionedField(label: "Category", text: $category)
                Toggle("Publish to client portals (visible to clients)", isOn: $isPublic)
                Section {
                    LongTextBox(Self.bodyLabel, text: $body_, minHeight: 220).accessibilityLabel(Self.bodyLabel)
                } header: {
                    Text(Self.bodyLabel).macSectionHeading().textCase(nil).accessibilityHidden(true)
                }
                if article != nil {
                    Button("Delete permanently", role: .destructive) { confirmingDelete = true }.destructiveTint().disabled(busy)
                }
            }
            // Deleting cannot be undone, so it takes a second, deliberate step (kb.php's words).
            .confirmationDialog("Delete this article permanently?",
                                isPresented: $confirmingDelete, titleVisibility: .visible) {
                Button("Delete permanently", role: .destructive) {
                    if let a = article { Task { await delete(a.id) } }
                }
                Button("Cancel", role: .cancel) {}
            } message: {
                Text("It does not go to the trash, so this cannot be undone.")
            }
            .navigationTitle(article == nil ? "New article" : "Edit article")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                // A save or delete cannot be called back once sent, so the sheet stays until it
                // finishes (and the article screen then knows whether the article is gone).
                ToolbarItem(placement: .cancellationAction) { Button("Cancel") { requestClose() }.disabled(busy) }
                ToolbarItem(placement: .confirmationAction) {
                    // Left enabled: a missing title is explained by the error banner, not a dimmed button.
                    Button("Save") { Task { await save() } }.disabled(busy)
                }
            }
            // Unsaved edits are not thrown away by a swipe down; Cancel and the VoiceOver
            // escape gesture ask first.
            .interactiveDismissDisabled(busy || hasChanges)
            .accessibilityAction(.escape) { requestClose() }
            .discardQuestion("Discard your changes to this article?", asking: $confirmingDiscard, discard: "Discard changes") { dismiss() }
            .onAppear {
                // Once only, so a second appearance never resets what has been typed.
                guard !filled else { return }
                filled = true
                if let a = article { title = a.title; category = a.category ?? ""; body_ = a.body ?? ""; isPublic = a.isPublic }
                initial = [title, category, body_]; initialPublic = isPublic
            }
        }
    }

    private func requestClose() {
        guard !busy else { return }
        if hasChanges { confirmingDiscard = true } else { dismiss() }
    }

    // The presenter announces the result once the sheet has gone.
    private func save() async {
        if title.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
            showFormError("Title: enter a title for the article.", in: &error); return
        }
        busy = true; error = nil
        var b: [String: Any] = ["title": title, "category": category, "body": body_, "is_public": isPublic ? 1 : 0]
        if let a = article { b["id"] = a.id } else { b["idem_key"] = idem.key(for: b) }
        do { let _: OKResponse = try await api.call("save_kb", body: b); idem.answered(); onDone(false); dismiss() }
        catch {
            idem.failed(error)
            busy = false
            showFormError(article == nil ? IdemKey.message(for: error, what: "the article") : error.localizedDescription, in: &self.error)
        }
    }
    private func delete(_ id: Int) async {
        busy = true; error = nil
        do { let _: OKResponse = try await api.call("delete_kb", body: ["id": id]); onDone(true); dismiss() }
        catch { busy = false; showFormError(error.localizedDescription, in: &self.error) }
    }
}

/// One piece of an article body.
enum KBBlock {
    case heading(String)
    /// A list item with its bullet ("•") or number ("2.").
    case item(marker: String, text: String)
    case paragraph(String)
}

/// The article body read as kb.php's plain_text_html() reads it: a line starting "# " to
/// "###### " is a heading; "- ", "* " or "• " a bulleted item and "1. " or "1) " a numbered
/// one (numbered on from the first item's number, and a line right after an item continues
/// it); a "---" line is dropped; blank lines separate paragraphs, which keep their line
/// breaks. The text is shown as written (no markdown is read into it).
func kbBlocks(_ body: String) -> [KBBlock] {
    func match(_ line: String, _ pattern: String) -> [String]? {
        guard let re = try? NSRegularExpression(pattern: pattern),
              let m = re.firstMatch(in: line, range: NSRange(line.startIndex..., in: line)) else { return nil }
        return (0..<m.numberOfRanges).map { i in
            Range(m.range(at: i), in: line).map { String(line[$0]) } ?? ""
        }
    }
    var blocks: [KBBlock] = []
    var para: [String] = []
    var listKind = ""          // "ul", "ol" or "" outside a list
    var items: [[String]] = []
    var start = 1
    func flush() {
        if !para.isEmpty { blocks.append(.paragraph(para.joined(separator: "\n"))); para = [] }
        for (i, lines) in items.enumerated() {
            blocks.append(.item(marker: listKind == "ol" ? "\(start + i)." : "•", text: lines.joined(separator: "\n")))
        }
        listKind = ""; items = []; start = 1
    }
    let text = body.replacingOccurrences(of: "\r\n", with: "\n").replacingOccurrences(of: "\r", with: "\n")
    for line in text.components(separatedBy: "\n") {
        let trimmed = line.trimmingCharacters(in: .whitespaces)
        if trimmed.isEmpty { flush(); continue }
        if match(line, "^\\s*([-*_])(?:\\s*\\1){2,}\\s*$") != nil { flush(); continue }
        if let m = match(line, "^\\s{0,3}#{1,6}\\s+(.+?)[\\s#]*$") {
            let t = m[1].trimmingCharacters(in: .whitespaces)
            if !t.isEmpty { flush(); blocks.append(.heading(t)); continue }
        }
        var kind = "", item = "", number = 1
        if let m = match(line, "^\\s*[-*•]\\s+(.+)$") { kind = "ul"; item = m[1] }
        else if let m = match(line, "^\\s*(\\d{1,3})[.)]\\s+(.+)$") { kind = "ol"; item = m[2]; number = max(1, Int(m[1]) ?? 1) }
        if !kind.isEmpty {
            if !para.isEmpty || listKind != kind {
                flush()
                listKind = kind
                start = kind == "ol" ? number : 1
            }
            items.append([item.trimmingCharacters(in: .whitespaces)])
            continue
        }
        if !listKind.isEmpty, !items.isEmpty { items[items.count - 1].append(trimmed); continue }
        para.append(trimmed)
    }
    flush()
    return blocks
}

/// Article or agreement text as headings, list items and paragraphs, one VoiceOver element each.
struct KBBlocksView: View {
    let text: String
    /// The rows' ids are "<scope>-<position>". A screen that shows two texts gives each its own
    /// (round 2, WI2-5: Software update shows the notes of the version offered and of the one
    /// downloaded, and scrolls back to the paragraph the person was reading after a lock).
    var scope = "block"
    var body: some View {
        ScopedIndexedForEach(scope, kbBlocks(text)) { index, b in
            Group {
                switch b {
                case .heading(let t):
                    Text(t).font(.headline).padding(.top, 4).accessibilityAddTraits(.isHeader)
                case .item(let marker, let t):
                    HStack(alignment: .firstTextBaseline, spacing: 6) { Text(marker).font(.body); Text(t).font(.body) }
                        .accessibilityElement(children: .combine)
                case .paragraph(let t):
                    Text(t).font(.body)
                }
            }
            .readingText()   // 4.45.0 (IP16): an agreement or a training text is read at length
            .adminPlaced("\(scope)-\(index)")   // nothing outside an administration screen
        }
    }
}

/// kb.php's article line (4.37.0, S26): "<category> · updated <date> · <author>".
func kbMeta(category: String?, updated: String?, author: String?) -> String {
    [category.flatMap { $0.isEmpty ? nil : $0 },
     updated.flatMap { $0.isEmpty ? nil : "updated " + formatDate($0) },
     author.flatMap { $0.isEmpty ? nil : $0 }].compactMap { $0 }.joined(separator: " · ")
}

/// What the knowledge base list opens (4.44.0).
enum KnowledgeRoute: Hashable { case ask, article(Int) }

/// ScopedForEach (MacNavigation.swift) for lists that have no ids of their own and are told
/// apart by position: each row's id is "<scope>-<position>", or "<scope>-<key>" when a key
/// is given. On the Mac a List is one table and tells rows apart by id across the whole
/// table, so a bare position (0, 1, 2…) would be taken for the record with that number in
/// another loop of the same list.
struct ScopedIndexedForEach<Item, Row: View>: View {
    private struct Scoped: Identifiable { let id: String; let index: Int; let item: Item }
    private let rows: [Scoped]
    private let row: (Int, Item) -> Row
    init(_ scope: String, _ items: [Item], key: ((Item) -> String)? = nil, @ViewBuilder row: @escaping (Int, Item) -> Row) {
        rows = items.enumerated().map { Scoped(id: "\(scope)-\(key?($0.element) ?? String($0.offset))", index: $0.offset, item: $0.element) }
        self.row = row
    }
    var body: some View { ForEach(rows) { row($0.index, $0.item) } }
}
