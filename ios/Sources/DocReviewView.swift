import SwiftUI

/// One note flagged for documentation review (GET doc_review). Tolerant: a null field must
/// not blank the list.
struct DocReviewItem: Decodable, Identifiable {
    var id: Int { noteId }
    let clientId: Int
    let clientName: String
    let noteId: Int
    let subject: String
    let flaggedFor: String
    let createdAt: String
    /// 4.49.0: the note's text as it stood when the list was read, sent back with a review so a
    /// note edited meanwhile is not reviewed unread; "" from an older server, which offers no review.
    let fingerprint: String
    private enum CodingKeys: String, CodingKey { case clientId, clientName, noteId, subject, flaggedFor, createdAt, fingerprint }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        noteId = try c.decode(Int.self, forKey: .noteId)
        clientId = (try? c.decode(Int.self, forKey: .clientId)) ?? 0
        clientName = (try? c.decode(String.self, forKey: .clientName)) ?? ""
        subject = (try? c.decode(String.self, forKey: .subject)) ?? ""
        flaggedFor = (try? c.decode(String.self, forKey: .flaggedFor)) ?? ""
        createdAt = (try? c.decode(String.self, forKey: .createdAt)) ?? ""
        fingerprint = (try? c.decode(String.self, forKey: .fingerprint)) ?? ""
    }
}

struct DocReviewResponse: Decodable {
    let items: [DocReviewItem]
    private enum CodingKeys: String, CodingKey { case items }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        items = (try? c.decode([DocReviewItem].self, forKey: .items)) ?? []
    }
}

/// Notes flagged for documentation review. Opening one goes to the client's record, with
/// VoiceOver put on that note (as Alerts opens a client).
struct DocReviewView: View {
    @EnvironmentObject var api: API
    @State private var items: [DocReviewItem] = []
    @State private var loaded = false
    @State private var error: String?
    /// The note being opened: its client's record, with VoiceOver put on the note.
    @State private var opening: DocReviewItem?
    /// 4.49.0: the note whose review is being recorded ("Record why this note is acceptable"),
    /// the server's sentence once it is, and where the note was in the list.
    @State private var acking: DocReviewItem?
    @State private var ackResult: String?
    @State private var ackGone: String?
    @State private var ackIndex = 0
    @State private var confirmation: String?
    /// After a review takes its note off the list, VoiceOver is put on the note that took its
    /// place (-1: the empty text).
    @AccessibilityFocusState private var focused: Int?

    /// 4.49.0: a review can be recorded with client access, on a server that sends the fingerprint.
    private func canAck(_ item: DocReviewItem) -> Bool {
        api.can("clients") && api.serverAtLeast(4, 49) && !item.fingerprint.isEmpty
    }

    var body: some View {
        // 4.44.0: on the Mac a note opens on Return or VO-Space, not when arrowed onto, and on
        // the section's path, so Go › Back (Command-[) comes back here.
        OpeningList(DocReviewRoute.self) {
            if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
            if let confirmation {
                Text(confirmation).font(.callout.weight(.medium)).foregroundStyle(Color.brandTeal)
            }
            if loaded {
                if items.isEmpty {
                    Text("No notes are flagged for review.").foregroundStyle(Color.secondaryText)
                        .accessibilityFocused($focused, equals: -1)
                }
                Section {
                    ScopedForEach("note", items) { item in
                        row(item).accessibilityFocused($focused, equals: item.noteId)
                        // 4.49.0: the website's "Record review", a button after the note's own item.
                        if canAck(item) {
                            CaseworkRowButton(visible: CaseworkWords.ackButton,
                                              name: "\(CaseworkWords.ackButton): \(item.clientName), \(item.subject)",
                                              systemImage: "checkmark.seal") { acking = item }
                        }
                    }
                } header: {
                    Text("Flagged notes (\(items.count))").font(.headline).foregroundStyle(.primary).textCase(nil)
                        .accessibilityAddTraits(.isHeader)
                } footer: {
                    Text("Opening a note goes to the client's record, at that note.")
                        .foregroundStyle(Color.secondaryText)
                }
            } else if error == nil {
                ProgressView("Loading flagged notes…")
            }
        }
        .navigationTitle("Documentation review")
        .pushedDestination(isPresented: Binding(get: { opening != nil }, set: { if !$0 { opening = nil } })) {
            if let opening { ClientDetailView(clientId: opening.clientId, focusNoteId: opening.noteId) }
        }
        #if os(macOS)
        .routeDestination(for: DocReviewRoute.self) { route in
            switch route {
            case .note(let clientId, let noteId): ClientDetailView(clientId: clientId, focusNoteId: noteId)
            }
        }
        #endif
        .sheet(item: $acking, onDismiss: afterAck) { item in
            DocReviewAckSheet(item: item, reload: { await reloaded(item.noteId) },
                              onDone: { message in
                                  ackIndex = items.firstIndex { $0.noteId == item.noteId } ?? 0
                                  ackResult = message
                              },
                              onGone: { message in ackGone = message })
        }
        .screenRefreshable { await load() }
        .task { await load() }
    }

    /// 4.49.0: the list read again for the review form after the server said the note was edited
    /// (409, stale): the note as it now is, or nil when it is no longer flagged.
    private func reloaded(_ noteId: Int) async -> DocReviewItem? {
        await load()
        return items.first { $0.noteId == noteId && !$0.fingerprint.isEmpty }
    }

    /// 4.49.0: the review form closed. Recorded: the list is read again, VoiceOver is put on the
    /// note that took the reviewed one's place, and the server's sentence is said once, after it.
    /// The note left the list while the form was open: the server's sentence is the error summary.
    private func afterAck() {
        if let gone = ackGone {
            ackGone = nil
            showFormError(gone, in: &error)
            return
        }
        guard let message = ackResult else { return }
        ackResult = nil
        let index = ackIndex
        Task { @MainActor in
            await load()
            confirmation = message
            try? await Task.sleep(nanoseconds: 500_000_000)
            focused = items.isEmpty ? -1 : items[min(index, items.count - 1)].noteId
            A11y.announce(message, queued: true)
        }
    }

    #if os(macOS)
    /// On the Mac: one item, the note's words, that opens the client's record at the note.
    @ViewBuilder private func row(_ item: DocReviewItem) -> some View {
        if api.can("clients") && item.clientId > 0 {
            OpenRow(value: DocReviewRoute.note(client: item.clientId, note: item.noteId)) { rowText(item) }
                .accessibilityLabel(spoken(item))
        } else {
            rowText(item).accessibilityElement(children: .ignore).accessibilityLabel(spoken(item))
        }
    }

    private func rowText(_ item: DocReviewItem) -> some View {
        VStack(alignment: .leading, spacing: 3) {
            Text(item.clientName).font(.body.weight(.semibold))
            Text(item.subject)
            Text([item.flaggedFor.isEmpty ? nil : "Flagged for \(item.flaggedFor)",
                  item.createdAt.isEmpty ? nil : formatDateTime(item.createdAt)]
                .compactMap { $0 }.joined(separator: " · "))
                .font(.caption).foregroundStyle(Color.secondaryText)
        }
        .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
    }
    #else
    private func row(_ item: DocReviewItem) -> some View {
        let canOpen = api.can("clients") && item.clientId > 0
        return Button { if canOpen { opening = item } } label: {
            VStack(alignment: .leading, spacing: 3) {
                Text(item.clientName).font(.body.weight(.semibold))
                Text(item.subject)
                Text([item.flaggedFor.isEmpty ? nil : "Flagged for \(item.flaggedFor)",
                      item.createdAt.isEmpty ? nil : formatDateTime(item.createdAt)]
                    .compactMap { $0 }.joined(separator: " · "))
                    .font(.caption).foregroundStyle(Color.secondaryText)
            }
            .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .disabled(!canOpen)
        // One stop: client, note, why it was flagged and when; opening is its action.
        .accessibilityElement(children: VoiceOverRows.children)
        .accessibilityLabel(spoken(item))
        .helpInLabel(canOpen ? "Opens the client's record at this note." : "", label: spoken(item), inputLabels: [item.clientName, spoken(item)])
        .accessibilityAddTraits(canOpen ? .isButton : [])
        .accessibilityActions {
            if canOpen { Button("Open note") { opening = item } }
        }
    }
    #endif

    private func spoken(_ item: DocReviewItem) -> String {
        var parts = [item.clientName, item.subject]
        if !item.flaggedFor.isEmpty { parts.append("flagged for \(item.flaggedFor)") }
        if !item.createdAt.isEmpty { parts.append(formatDateTime(item.createdAt)) }
        return parts.joined(separator: ", ")
    }

    private func load() async {
        do {
            error = nil
            let r: DocReviewResponse = try await api.call("doc_review")
            items = r.items
            loaded = true
        } catch APIError.server(let message) where message == "Unknown action." {
            showFormError("This server does not offer documentation review in the app yet.", in: &self.error)
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }
}

/// A flagged note, opened at its client's record (4.44.0; the Mac's path).
enum DocReviewRoute: Hashable { case note(client: Int, note: Int) }
