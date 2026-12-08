import AuthenticationServices
import CryptoKit
import Foundation
#if os(iOS)
import UIKit
#else
import AppKit
#endif

/// 4.39.0: Sign in with Microsoft from the app (RFC 8252). The website's own sso.php does the
/// Microsoft part and hands back a one-time code that only this sign-in can redeem: the code is
/// tied to a PKCE challenge whose verifier never leaves this phone until sso_exchange.
enum MicrosoftSignIn {
    /// The app's own id (the bundle id, lower-cased), sent as `app` and used as the callback
    /// scheme. Read at run time, so a white-label build returns to its own app.
    static var appId: String { (Bundle.main.bundleIdentifier ?? "").lowercased() }

    /// 4.39.0 review (I6): the server's own rule for an app id (sso.php). An id it would refuse
    /// gets no button, so nobody is sent to a page that cannot come back.
    static func appIdIsValid(_ id: String) -> Bool {
        id.count <= 100 && id.range(of: #"^[a-z][a-z0-9-]*(\.[a-z0-9-]+)+$"#, options: .regularExpression) != nil
    }

    /// The unreserved characters RFC 7636 allows in a verifier.
    static let verifierAlphabet = Array("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~")

    /// `count` random bytes from the system's secure generator; nil if it fails (never guessed).
    static func randomBytes(_ count: Int) -> [UInt8]? {
        var bytes = [UInt8](repeating: 0, count: count)
        guard SecRandomCopyBytes(kSecRandomDefault, count, &bytes) == errSecSuccess else { return nil }
        return bytes
    }

    /// 64 characters from the verifier alphabet. Bytes of 198 or more are skipped, so each of
    /// the 66 characters is equally likely.
    static func makeVerifier() -> String? {
        var out: [Character] = []
        while out.count < 64 {
            guard let bytes = randomBytes(96) else { return nil }
            for b in bytes where b < 198 && out.count < 64 {
                out.append(verifierAlphabet[Int(b) % verifierAlphabet.count])
            }
        }
        return String(out)
    }

    /// base64url(SHA-256(verifier)) without padding: 43 characters.
    static func challenge(for verifier: String) -> String {
        let digest = SHA256.hash(data: Data(verifier.utf8))
        return Data(digest).base64EncodedString()
            .replacingOccurrences(of: "+", with: "-")
            .replacingOccurrences(of: "/", with: "_")
            .replacingOccurrences(of: "=", with: "")
    }

    /// 32 random hex characters, kept in memory and checked on the way back.
    static func makeState() -> String? {
        randomBytes(16).map { $0.map { String(format: "%02x", $0) }.joined() }
    }

    /// `{website}/sso.php?start=1&app=...&app_challenge=...&app_state=...`
    static func startURL(website: URL, appId: String, challenge: String, state: String) -> URL? {
        guard let page = URL(string: "sso.php", relativeTo: website)?.absoluteURL,
              var parts = URLComponents(url: page, resolvingAgainstBaseURL: false) else { return nil }
        parts.queryItems = [URLQueryItem(name: "start", value: "1"), URLQueryItem(name: "app", value: appId),
                            URLQueryItem(name: "app_challenge", value: challenge), URLQueryItem(name: "app_state", value: state)]
        return parts.url
    }

    /// The code from the website's return address, or nil when it is not this sign-in's answer:
    /// another scheme or host, a state other than the pending one, or no sign-in pending.
    /// Anything that is not ours is ignored without a word.
    static func callbackCode(_ url: URL, appId: String, pendingState: String?) -> String? {
        guard let pendingState, !pendingState.isEmpty,
              url.scheme?.lowercased() == appId, !appId.isEmpty, url.host == "sso",
              let items = URLComponents(url: url, resolvingAgainstBaseURL: false)?.queryItems,
              items.first(where: { $0.name == "state" })?.value == pendingState,
              let code = items.first(where: { $0.name == "code" })?.value, !code.isEmpty else { return nil }
        return code
    }
}

/// The system sign-in sheet. Ephemeral, so no website or Microsoft cookies stay in Safari.
final class MicrosoftBrowser: NSObject, ASWebAuthenticationPresentationContextProviding {
    enum Outcome {
        case returned(URL)
        case cancelled
        case failed
    }

    private var session: ASWebAuthenticationSession?
    private var anchor: ASPresentationAnchor?

    /// Opens `url` and waits for the sheet to come back to `scheme`, or to be closed.
    @MainActor func open(_ url: URL, scheme: String) async -> Outcome {
        // 4.39.0 review (I1): one sheet at a time.
        guard session == nil else { return .failed }
        // The key window, read here on the main actor and handed to the sheet when it asks.
        #if os(macOS)
        // The Mac app's key window (the sign-in window or the sheet that asked).
        if let key = NSApp.keyWindow ?? NSApp.mainWindow ?? NSApp.windows.first { anchor = key }
        #else
        let windows = UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.flatMap(\.windows)
        if let key = windows.first(where: \.isKeyWindow) ?? windows.first { anchor = key }
        #endif
        return await withCheckedContinuation { (waiter: CheckedContinuation<Outcome, Never>) in
            // Answered once: a sheet that cannot start may also call its handler.
            let once = Once(waiter)
            let session = ASWebAuthenticationSession(url: url, callbackURLScheme: scheme) { [weak self] callback, error in
                self?.session = nil
                if let callback {
                    once.finish(.returned(callback))
                } else if let error = error as? ASWebAuthenticationSessionError, error.code == .canceledLogin {
                    once.finish(.cancelled)
                } else {
                    once.finish(.failed)
                }
            }
            session.prefersEphemeralWebBrowserSession = true
            session.presentationContextProvider = self
            self.session = session
            if !session.start() {
                self.session = nil
                once.finish(.failed)
            }
        }
    }

    func presentationAnchor(for session: ASWebAuthenticationSession) -> ASPresentationAnchor { anchor ?? ASPresentationAnchor() }

    private final class Once {
        private var waiter: CheckedContinuation<Outcome, Never>?
        private let lock = NSLock()
        init(_ waiter: CheckedContinuation<Outcome, Never>) { self.waiter = waiter }
        func finish(_ outcome: Outcome) {
            lock.lock()
            let w = waiter
            waiter = nil
            lock.unlock()
            w?.resume(returning: outcome)
        }
    }
}
