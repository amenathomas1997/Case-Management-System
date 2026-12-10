import SwiftUI

// 4.45.0, parity with the Android app (workspace and services): what several screens share.

/// The reply to an "add" (add_device_request, add_worksite, add_cohort, add_contract): the new
/// record's id, so it can be opened straight away, and the server's sentence when it sends one.
/// Tolerant: once the server says ok, a missing id must not turn a created record into an
/// error the person would retry (the list is shown instead, as before 4.45.0).
struct CreatedRecordReply: Decodable {
    let id: Int?
    let message: String?
    private enum CodingKeys: String, CodingKey { case id, message }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        let number = (try? c.decode(Int.self, forKey: .id)) ?? Int((try? c.decode(String.self, forKey: .id)) ?? "")
        id = (number ?? 0) > 0 ? number : nil
        let text = (try? c.decodeIfPresent(String.self, forKey: .message)) ?? nil
        message = (text ?? "").isEmpty ? nil : text
    }
}

/// Opens a record once it has been created (see `opensCreated`).
private struct OpensCreated<Route: Hashable, Screen: View>: ViewModifier {
    @Binding var id: Int?
    let route: (Int) -> Route
    let screen: (Int) -> Screen
    #if os(macOS)
    @Environment(\.stackRouter) private var router
    #else
    @Environment(\.routeResolvers) private var routes
    #endif

    func body(content: Content) -> some View {
        #if os(macOS)
        // On the stack's path, as a row opened by Return is: Go › Back returns to the list.
        content.onValueChange(of: id) { new in
            guard let new else { return }
            id = nil
            router?.open(route(new))
        }
        #else
        content.pushedDestination(isPresented: Binding(get: { id != nil }, set: { if !$0 { id = nil } })) {
            if let id { screen(id).environment(\.routeResolvers, routes) }
        }
        #endif
    }
}

extension View {
    /// 4.45.0: after an "add" sheet has closed, the new record opens (as the Android app does)
    /// instead of leaving the person to find it in the list. Set `id` to the new record's id.
    /// Mac: `route` is opened on the stack (the list's own route, already given a screen by
    /// routeDestination). iPhone: `screen` is pushed. Put it before the list's routeDestination,
    /// so the opened screen's own rows find their screens.
    func opensCreated<Route: Hashable, Screen: View>(_ id: Binding<Int?>, route: @escaping (Int) -> Route,
                                                     @ViewBuilder screen: @escaping (Int) -> Screen) -> some View {
        modifier(OpensCreated(id: id, route: route, screen: screen))
    }
}

/// What is said once a new record has opened: "Request created. It is open now."
func createdAndOpenText(_ created: String) -> String { created + " It is open now." }
