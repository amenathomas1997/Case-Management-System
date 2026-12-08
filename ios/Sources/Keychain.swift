import Foundation
import Security

/// Minimal Keychain wrapper for the API session token.
/// Hardware-encrypted, this-device-only, excluded from backups, and readable only while the
/// phone is unlocked (the app has no background work that needs it while locked).
enum Keychain {
    /// The app's own ID (4.6.0: CMS_BUNDLE_ID), so each organisation's build keeps its own items.
    private static let service = Bundle.main.bundleIdentifier ?? "cms"

    #if os(macOS)
    /// The Mac app (4.41.0) signed with its own keychain group keeps the token as the iPhone
    /// does, in the data-protection keychain under that group (this Mac only, readable while it
    /// is unlocked). A local build signed without the group uses the login keychain, where the
    /// app's sandbox keeps the item to the app.
    private static let dataProtection: Bool = {
        guard let task = SecTaskCreateFromSelf(nil) else { return false }
        return SecTaskCopyValueForEntitlement(task, "keychain-access-groups" as CFString, nil) != nil
    }()
    #endif

    /// The item for `key`, in the keychain this build keeps it in.
    private static func itemQuery(_ key: String) -> [String: Any] {
        var base: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: service,
            kSecAttrAccount as String: key,
        ]
        #if os(macOS)
        if dataProtection { base[kSecUseDataProtectionKeychain as String] = true }
        #endif
        return base
    }

    static func save(_ value: String, for key: String) {
        let base = itemQuery(key)
        SecItemDelete(base as CFDictionary)
        guard !value.isEmpty, let data = value.data(using: .utf8) else { return }
        var attributes = base
        attributes[kSecValueData as String] = data
        attributes[kSecAttrAccessible as String] = kSecAttrAccessibleWhenUnlockedThisDeviceOnly
        SecItemAdd(attributes as CFDictionary, nil)
    }

    static func load(_ key: String) -> String {
        let base = itemQuery(key)
        var query = base
        query[kSecReturnData as String] = true
        query[kSecReturnAttributes as String] = true
        query[kSecMatchLimit as String] = kSecMatchLimitOne
        var result: AnyObject?
        guard SecItemCopyMatching(query as CFDictionary, &result) == errSecSuccess,
              let item = result as? [String: Any],
              let data = item[kSecValueData as String] as? Data,
              let value = String(data: data, encoding: .utf8) else { return "" }
        // An item saved by an earlier build could be read while the phone was locked: it moves
        // to the when-unlocked class in place (if that fails it stays as it was, and is tried
        // again at the next launch).
        if (item[kSecAttrAccessible as String] as? String) != (kSecAttrAccessibleWhenUnlockedThisDeviceOnly as String) {
            SecItemUpdate(base as CFDictionary,
                          [kSecAttrAccessible as String: kSecAttrAccessibleWhenUnlockedThisDeviceOnly] as CFDictionary)
        }
        return value
    }

    static func delete(_ key: String) {
        let query = itemQuery(key)
        SecItemDelete(query as CFDictionary)
    }
}
