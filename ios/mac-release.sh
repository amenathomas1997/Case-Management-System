#!/bin/bash
# Builds the Mac app for a direct download (see MAC-APP.md): archives the CaseManagementMac scheme
# (Release), signs it with your team's Developer ID Application certificate, has Apple notarize it,
# staples the ticket and zips it as "<display name>-Mac-<version>.zip" for the GitHub release.
#
#   ios/mac-release.sh [folder]      the zip goes in folder (default ios/build/mac)
#
# Signs with the Apple account signed in to Xcode (Xcode, Settings, Accounts) for CMS_TEAM
# (ios/Private.xcconfig or ios/project.yml). Notarizes with the keychain profile saved by
# `xcrun notarytool store-credentials` (default name cms-notary; set CMS_NOTARY_PROFILE for
# another). The app-specific password stays in your keychain: this script never asks for it,
# reads it or prints it.
set -euo pipefail
START="$PWD"
cd "$(dirname "$0")/.."

# A folder given on the command line is read from where the script was run.
if [ -n "${1:-}" ]; then
  case "$1" in /*) OUT="$1" ;; *) OUT="$START/$1" ;; esac
else
  OUT="ios/build/mac"
fi
PROFILE="${CMS_NOTARY_PROFILE:-cms-notary}"
WORK="ios/build/mac-work"
PROJECT="ios/CaseManagement.xcodeproj"
SCHEME="CaseManagementMac"

stop() { printf '%s\n' "$1" >&2; exit 1; }

# 4.45.0 round 2: the widget inside an app ($1) must carry that app's own version and build.
# macOS chooses between copies of a widget by version, so a widget that says another version
# (or 0) can lose to an older copy still on the Mac. Neither the signature nor notarization
# looks at this, so it is checked here: after the build, before anything is signed for release,
# and again on the signed app before it is sent to Apple. $2 says which app is being checked.
plist_value() { [ -f "$1" ] || return 0; /usr/libexec/PlistBuddy -c "Print :$2" "$1" 2>/dev/null || true; }
check_widget_version() {
  local app="$1" what="$2" widget="$1/Contents/PlugIns/CaseManagementMacWidget.appex"
  [ -d "$widget" ] || stop "The $what has no widget inside it (Contents/PlugIns/CaseManagementMacWidget.appex). Check the CaseManagementMacWidget target in ios/project.yml, then run this again."
  local app_version app_build widget_version widget_build
  app_version="$(plist_value "$app/Contents/Info.plist" CFBundleShortVersionString)"
  app_build="$(plist_value "$app/Contents/Info.plist" CFBundleVersion)"
  widget_version="$(plist_value "$widget/Contents/Info.plist" CFBundleShortVersionString)"
  widget_build="$(plist_value "$widget/Contents/Info.plist" CFBundleVersion)"
  [ -n "$app_version" ] && [ -n "$app_build" ] \
    || stop "The version and build of the $what could not be read from its Info.plist. Nothing was sent to Apple."
  if [ "$widget_version" != "$app_version" ] || [ "$widget_build" != "$app_build" ]; then
    stop "The widget inside the $what says version ${widget_version:-none} (build ${widget_build:-none}), but the app is version $app_version (build $app_build). They must be the same. Nothing was sent to Apple. In ios/project.yml the Mac app and CaseManagementMacWidget must both take the macVersion setting group, and the widget's Info.plist must use \$(MARKETING_VERSION) and \$(CURRENT_PROJECT_VERSION). Fix that, then run this again."
  fi
}

# Asks a yes/no question when someone is at the keyboard; answers no when run unattended.
ask() { [ -t 0 ] || return 1; local a; read -r -p "$1 [y/N] " a; [ "$a" = y ] || [ "$a" = Y ] || [ "$a" = yes ]; }

command -v xcodebuild >/dev/null 2>&1 && xcodebuild -version >/dev/null 2>&1 \
  || stop "Xcode is not installed or not set up. Install Xcode from the Mac App Store, open it once to finish setting it up, then run this again."
if ! command -v xcodegen >/dev/null 2>&1; then
  if command -v brew >/dev/null 2>&1 && ask "xcodegen is not installed. Install it now with Homebrew?"; then
    brew install xcodegen || stop "Homebrew could not install xcodegen. Run: brew install xcodegen, then run this again."
  else
    stop "xcodegen is not installed. Install it with: brew install xcodegen (Homebrew is at brew.sh). Then run this again."
  fi
fi

xcodegen generate --spec ios/project.yml --project ios >/dev/null

# The team and icon set the build uses (from Private.xcconfig when it sets them). Neither is printed.
SETTINGS="$(xcodebuild -project "$PROJECT" -scheme "$SCHEME" -configuration Release -showBuildSettings 2>/dev/null)"
setting() { printf '%s\n' "$SETTINGS" | awk -v key="$1" '$1 == key && $2 == "=" { sub(/^[^=]*= /, ""); print; exit }'; }
TEAM="$(setting DEVELOPMENT_TEAM)"
[ -n "$TEAM" ] || stop "CMS_TEAM is not set. Put your 10-character Apple team ID (Apple Developer, Membership) in ios/project.yml (CMS_TEAM: \"ABCDE12345\"; the Phone apps page sets it in the kit) or in ios/Private.xcconfig (CMS_TEAM = ABCDE12345), then run this again."

# The notarization profile: saved once in the keychain. Offered here when it is missing; the
# password is typed into Apple's own tool, never into this script.
if ! xcrun notarytool history --keychain-profile "$PROFILE" >/dev/null 2>&1; then
  echo "No notarization profile named $PROFILE is saved in your keychain (or Apple could not be reached)."
  echo "It needs an app-specific password: make one at account.apple.com, Sign-In and Security, App-Specific Passwords."
  if ask "Save the profile now?"; then
    read -r -p "The email of your Apple developer account: " APPLE_ID
    [ -n "$APPLE_ID" ] || stop "No email was given. Run this again."
    xcrun notarytool store-credentials "$PROFILE" --apple-id "$APPLE_ID" --team-id "$TEAM" \
      || stop "The profile was not saved. Check the email and the app-specific password, then run this again."
  else
    stop "Save it once with: xcrun notarytool store-credentials $PROFILE --apple-id <your Apple developer email> --team-id $TEAM (MAC-APP.md says how), then run this again."
  fi
fi
# Only a Developer ID Application certificate of that team (its name ends in "(TEAM)").
IDENTITIES="$(security find-identity -v -p codesigning 2>/dev/null || true)"
printf '%s\n' "$IDENTITIES" | grep "Developer ID Application" | grep -F "($TEAM)\"" >/dev/null \
  || stop "No Developer ID Application certificate of your team (CMS_TEAM) is in your keychain. Create one in Xcode (Settings, Accounts, your team, Manage Certificates, the add button, Developer ID Application), then run this again."
ICON="$(setting ASSETCATALOG_COMPILER_APPICON_NAME)"
ICONSET="ios/Sources/Assets.xcassets/$ICON.appiconset"
# An icon set with only the iPhone's 1024-pixel image gets the Mac sizes made from it.
if ! grep -Eq '"idiom" *: *"mac"' "$ICONSET/Contents.json" 2>/dev/null; then
  echo "Adding the Mac sizes to the app icon…"
  bash ios/mac-icon-sizes.sh "$ICONSET" >/dev/null \
    || stop "The icon set named by CMS_APP_ICON has no Mac sizes and they could not be made. Run: ios/mac-icon-sizes.sh $ICONSET to see why."
fi

rm -rf "$WORK"
mkdir -p "$WORK" "$OUT"

echo "Building and signing the Mac app…"
SIGNIN_HINT="If the messages above mention an account, a team or a provisioning profile: in Xcode, open Settings, Accounts, and sign in with an Apple ID on your team (CMS_TEAM), then run this again."
xcodebuild -project "$PROJECT" -scheme "$SCHEME" -configuration Release \
  -destination 'generic/platform=macOS' -archivePath "$WORK/$SCHEME.xcarchive" -allowProvisioningUpdates archive \
  || stop "The Mac app could not be built. $SIGNIN_HINT"
# The widget's version, before the app is signed with the Developer ID.
ARCHIVED="$(find "$WORK/$SCHEME.xcarchive/Products" -maxdepth 3 -name '*.app' -print -quit 2>/dev/null || true)"
[ -n "$ARCHIVED" ] || stop "The build made no app in its archive. Read the messages above for why."
check_widget_version "$ARCHIVED" "built app"
xcodebuild -exportArchive -archivePath "$WORK/$SCHEME.xcarchive" -exportOptionsPlist ios/MacExportOptions.plist \
  -exportPath "$WORK/export" -allowProvisioningUpdates \
  || stop "The Mac app could not be signed with your Developer ID. $SIGNIN_HINT"

APP="$(find "$WORK/export" -maxdepth 1 -name '*.app' -print -quit)"
[ -n "$APP" ] || stop "The export made no app. Read the messages above for why."
# The app is built under its display name (CMS_MAC_PRODUCT_NAME in ios/project.yml). A build that
# sets another product name is still given out under its display name here. A slash cannot be
# in a file name, so it becomes a dash. (Renaming does not touch the signature.)
NAME="$(/usr/libexec/PlistBuddy -c 'Print :CFBundleDisplayName' "$APP/Contents/Info.plist")"
SAFE_NAME="${NAME//\//-}"
if [ "$(basename "$APP")" != "$SAFE_NAME.app" ]; then
  mv "$APP" "$WORK/export/$SAFE_NAME.app"
  APP="$WORK/export/$SAFE_NAME.app"
fi
# Read first, then checked: with pipefail, grep -q stopping early would fail the pipe.
SIGNATURE="$(codesign -dvv "$APP" 2>&1 || true)"
printf '%s\n' "$SIGNATURE" | grep "^Authority=Developer ID Application" >/dev/null \
  || stop "The app is not signed with a Developer ID Application certificate. Check the team in Xcode, Settings, Accounts."

# 4.45.0: the "Today's sessions" widget inside the app (Contents/PlugIns). Xcode signs it with
# the app when it exports; Apple notarizes only an app whose every part is signed with the
# Developer ID and the hardened runtime, and macOS loads only a sandboxed widget. Checked here,
# so a problem is said in a sentence before anything is sent to Apple.
WIDGET="$APP/Contents/PlugIns/CaseManagementMacWidget.appex"
[ -d "$WIDGET" ] || stop "The app has no widget inside it (Contents/PlugIns/CaseManagementMacWidget.appex). Check the CaseManagementMacWidget target in ios/project.yml, then run this again."
# Its version and build are the app's (checked again here, on the app that is about to be sent).
check_widget_version "$APP" "signed app"
WIDGET_SIGNATURE="$(codesign -dvv "$WIDGET" 2>&1 || true)"
printf '%s\n' "$WIDGET_SIGNATURE" | grep "^Authority=Developer ID Application" >/dev/null \
  || stop "The widget inside the app is not signed with a Developer ID Application certificate. Check the team in Xcode, Settings, Accounts."
printf '%s\n' "$WIDGET_SIGNATURE" | grep "flags=.*runtime" >/dev/null \
  || stop "The widget inside the app is not signed with the hardened runtime (ENABLE_HARDENED_RUNTIME in ios/project.yml)."
WIDGET_ENTITLEMENTS="$(codesign -d --entitlements - --xml "$WIDGET" 2>/dev/null || true)"
printf '%s\n' "$WIDGET_ENTITLEMENTS" | grep "com.apple.security.app-sandbox" >/dev/null \
  || stop "The widget inside the app is not sandboxed (its entitlements in ios/project.yml)."
codesign --verify --deep --strict "$APP" 2>/dev/null \
  || stop "The signed app does not verify. Run: codesign --verify --deep --strict -vv \"$APP\" to see why."

echo "Sending it to Apple to be notarized (this usually takes a few minutes)…"
ditto -c -k --keepParent "$APP" "$WORK/notarize.zip"
if RESULT="$(xcrun notarytool submit "$WORK/notarize.zip" --keychain-profile "$PROFILE" --wait --output-format plist 2>/dev/null)"; then
  SUBMIT_OK=1
else
  SUBMIT_OK=0
fi
ID="$(printf '%s' "$RESULT" | plutil -extract id raw -o - - 2>/dev/null || true)"
STATUS="$(printf '%s' "$RESULT" | plutil -extract status raw -o - - 2>/dev/null || true)"
if [ "$SUBMIT_OK" != 1 ] && [ -z "$STATUS" ]; then
  if [ -n "$ID" ]; then
    stop "Notarization could not be finished (submission $ID). Check its progress with: xcrun notarytool info $ID --keychain-profile $PROFILE"
  fi
  stop "The app could not be sent to Apple to be notarized. Check your connection, then run this again."
fi
if [ "$STATUS" != "Accepted" ]; then
  stop "Apple did not accept the app (status: ${STATUS:-unknown}, submission ${ID:-unknown}). See why with: xcrun notarytool log ${ID:-<submission id>} --keychain-profile $PROFILE"
fi

xcrun stapler staple "$APP"
xcrun stapler validate "$APP" >/dev/null
spctl --assess --type execute "$APP" 2>/dev/null \
  || stop "Gatekeeper does not accept the stapled app. Run: spctl --assess -vv --type execute \"$APP\" to see why."

VERSION="$(/usr/libexec/PlistBuddy -c 'Print :CFBundleShortVersionString' "$APP/Contents/Info.plist")"
ZIP_NAME="${SAFE_NAME// /-}"
ZIP="$OUT/$ZIP_NAME-Mac-$VERSION.zip"
rm -f "$ZIP"
ditto -c -k --keepParent "$APP" "$ZIP"
rm -rf "$WORK"
echo "Done: $ZIP is signed, notarized and stapled. Put it where your staff download it (the page CMS_MAC_DOWNLOAD_URL points to)."
