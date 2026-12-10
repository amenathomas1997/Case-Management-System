import Foundation

// 4.45.0: how the administration screens talk to the server (the admin_* actions). Apart from
// the rest of the API on purpose: an administration request is sent ONCE and never again by the
// app (no wait for sign-in and resend, no offline queue, no retry key), its answer is never kept
// (no offline copy), and nothing of the request or the answer is written anywhere.

extension API {
    /// Whether a proof id is held (what it is stays here).
    var holdsAdminProof: Bool { adminProofId != nil }

    /// One administration action, sent once. `body` nil: a GET. The proof id goes in a header,
    /// never in the address, and with administration actions only.
    func admin(_ action: String, body: [String: Any]? = nil, wait: TimeInterval = AdminRules.wait) async -> AdminAnswer {
        guard action.hasPrefix("admin_"), var parts = URLComponents(url: API.base, resolvingAgainstBaseURL: false) else {
            return AdminAnswer(status: 0, reply: [:], network: false, message: "That is not an administration action.")
        }
        parts.queryItems = [URLQueryItem(name: "action", value: action)]
        guard let url = parts.url else { return .lost(APIError.network.localizedDescription) }
        let sessionToken = token
        let drops = adminProofDrops
        var request = URLRequest(url: url)
        API.identifyApp(&request)
        request.httpMethod = body == nil ? "GET" : "POST"
        request.timeoutInterval = wait
        request.cachePolicy = .reloadIgnoringLocalAndRemoteCacheData
        if !sessionToken.isEmpty { request.setValue("Bearer \(sessionToken)", forHTTPHeaderField: "Authorization") }
        // The id this request carries (round 2, IOS2-17: its answer speaks of this id only).
        let carried = adminProofId
        if let proof = adminProofId { request.setValue(proof, forHTTPHeaderField: "X-Admin-Proof") }
        if let body {
            guard let data = try? JSONSerialization.data(withJSONObject: body) else {
                return AdminAnswer(status: 0, reply: [:], network: false, message: "This could not be prepared to send. Nothing was sent.")
            }
            request.setValue("application/json", forHTTPHeaderField: "Content-Type")
            request.httpBody = data
        }
        let data: Data
        let response: URLResponse
        do {
            (data, response) = try await API.session.data(for: request)
        } catch {
            return .lost(APIError.network.localizedDescription)
        }
        // A device reported lost: what the app keeps here goes and it signs out, as for any request.
        if let refusal = wipeIfReportedLost(response, data: data, sessionToken: sessionToken) {
            return AdminAnswer(status: 401, reply: [:], network: false, message: refusal)
        }
        guard token == sessionToken else { return .lost("Your account changed while this was being sent.") }
        let status = (response as? HTTPURLResponse)?.statusCode ?? 0
        if API.isRedirect(response) {
            return AdminAnswer(status: status, reply: [:], network: false, message: API.redirectRefused)
        }
        let reply = ((try? JSONSerialization.jsonObject(with: data)) as? [String: Any]) ?? [:]
        // An answer that is not the server's own JSON: for a change, whether it was done is not known.
        if reply.isEmpty, (200...299).contains(status) { return .lost("The server's answer could not be read.") }
        var answer = AdminAnswer(status: status, reply: reply, network: false, message: "")
        if !answer.ok {
            answer.message = AdminJSON.str(reply, "error")
                ?? (status == 401 ? "Your session ended, so this was not done. Sign in again." : "The server could not do that (answer \(status)).")
        }
        // The proof id: taken only from the answer that says "proved", dropped when an answer says it is of no more use.
        keepAdminProof(AdminRules.proofIdAfter(action: action, answer: answer, held: adminProofId, carried: carried), sentAt: drops)
        // The app session ended: sign-in is asked for above the open screens. Nothing is sent again.
        if status == 401 {
            dropAdminProof()
            expireSession()
        }
        return answer
    }

    /// The install or restore this device started and has not yet said the end of, for the
    /// account signed in. Four values only (AdminUpdateStarted.stored): no answer of the
    /// server's and nothing typed.
    var adminUpdateStarted: AdminUpdateStarted? {
        AdminUpdateStarted.parse(UserDefaults.standard.string(forKey: API.adminUpdateKey), owner: userId)
    }

    func noteAdminUpdateStarted(step: String, version: String) {
        guard userId > 0 else { return }
        UserDefaults.standard.set(AdminUpdateStarted(step: step, version: version, at: Date(), owner: userId).stored, forKey: API.adminUpdateKey)
    }

    /// Whether the Administration entry is shown: only once `me` has said the account holds the permission.
    var showsAdministration: Bool { AdminRules.entryShown(permsLoaded: permsLoaded, perms: perms) }
}
