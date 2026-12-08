# The Mac app

The Mac app (from 4.41.0) is the whole case management app on a Mac: the iPhone app's screens in a Mac window, with a sidebar and menus. It is built from the same code as the iPhone app (`ios/`, target `CaseManagementMac`) and given out as a direct download: signed with your organisation's Developer ID and notarized by Apple, so it opens without warnings. It is not in the Mac App Store.

It needs macOS 14.2 or later. Session recording comes to the Mac in 4.42.0; the voice assistant, widgets and Siri shortcuts are iPhone only.

## Once: what you need

1. **Your app's identity.** In `ios/Private.xcconfig` (git-ignored, see "Building your own apps" in README.md), set `CMS_TEAM` to your team ID and, for your own app ID, `CMS_MAC_BUNDLE_ID = org.yourorg.cms.mac`: your iPhone app's ID with `.mac` added, in lower case only (Sign in with Microsoft returns to the app through a link named after it, and the website knows the Mac app by the `.mac` ending). The display name, spoken name, sign-in line and default server are the iPhone app's (`CMS_DISPLAY_NAME`, `CMS_SPOKEN_NAME`, `CMS_SIGNIN_TITLE`, `CMS_DEFAULT_SERVER`). `CMS_MAC_DOWNLOAD_URL` is where the app's "Download" button sends staff when the website is newer than their Mac app (default: this project's GitHub releases page; set it to your own releases page, or leave it empty to hide the button).
2. **The icon at Mac sizes.** The Mac app uses the icon set named by `CMS_APP_ICON`. The built-in `AppIcon` has the Mac sizes. If you use your own icon set, run `ios/mac-icon-sizes.sh` on it once; it makes the Mac sizes from the set's 1024-pixel image (put your set's name in place of YourAppIcon):

   ```bash
   ios/mac-icon-sizes.sh ios/Sources/Assets.xcassets/YourAppIcon.appiconset
   ```

   `ios/mac-release.sh` stops and says so if the set has no Mac sizes.

3. **A Developer ID Application certificate.** In Xcode, open Settings, Accounts, choose your team, then Manage Certificates. Choose the add button, then Developer ID Application. Only the team's Account Holder can create one. It stays in your keychain.
4. **A notarization profile.** At account.apple.com, under Sign-In and Security, App-Specific Passwords, make a password named, for example, "Mac app notarization". Then save it in your keychain once:

   ```bash
   xcrun notarytool store-credentials cms-notary --apple-id you@yourorg.org --team-id ABCDE12345
   ```

   It asks for the app-specific password and keeps it in your keychain. Nothing else ever sees it: the release script uses the profile by name and never reads or prints the password. To use another profile name, set `CMS_NOTARY_PROFILE` when you run the script.

## Each release

From the release's tag:

```bash
ios/mac-release.sh
```

It checks for the certificate, the notarization profile, your team and the icon's Mac sizes first, and stops with a sentence saying what is missing. Then it archives the app, signs it with your Developer ID, sends it to Apple to be notarized (usually a few minutes), staples the ticket and zips it as `<display name>-Mac-<version>.zip` in `ios/build/mac` (or the folder you name: `ios/mac-release.sh ~/Desktop/mac`).

Attach the zip to the GitHub release (or wherever `CMS_MAC_DOWNLOAD_URL` points). The Mac app's version and build are the iPhone app's (`MARKETING_VERSION` and `CURRENT_PROJECT_VERSION` in `ios/project.yml`).

## What staff do

1. Download the zip from the release page and open it. It unzips to the app.
2. Drag the app to Applications, then open it there.
3. Sign in as on the iPhone: the server address if asked, email and password, then the two-step code; or Sign in with Microsoft where the organisation uses it.

The app locks when it opens, after 2 minutes away from it and when the Mac is handed to a client to sign; Touch ID or the Mac's login password unlocks it. The app keeps client information on the Mac only when the Mac has a login password; that information is encrypted on the disk only when FileVault is on (System Settings, Privacy & Security, FileVault), so turn FileVault on for every Mac that staff use for client work. When the website is updated to a newer release, the sidebar says "A newer Mac app, <version>, is available." with a Download button; download it and replace the app in Applications.

Keyboard: every control is reachable with Tab (turn on Keyboard navigation in System Settings, Keyboard, to reach buttons too) and with Full Keyboard Access. Command-F searches clients, Command-R refreshes the screen, Command-1 to Command-5 open Dashboard, Clients, Referrals, Schedule and Equipment, and Sign Out is in the app menu. In sheets, Return chooses the default button and Escape cancels.

## Another organisation

Set your own `CMS_*` values and icon as above, create your own Developer ID certificate and notarization profile with your own Apple account, and run `ios/mac-release.sh`. Apple requires each organisation to sign and notarize under its own developer account. Sign in with Microsoft needs nothing more on the website or in Microsoft Entra: it works for any app ID of the right shape.
