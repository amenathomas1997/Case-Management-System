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

command -v xcodegen >/dev/null 2>&1 || stop "xcodegen is not installed. Install it with: brew install xcodegen. Then run this again."

# Checked before anything is built, so a missing piece is said in one sentence.
xcrun notarytool history --keychain-profile "$PROFILE" >/dev/null 2>&1 \
  || stop "No notarization profile named $PROFILE is saved in your keychain, or Apple could not be reached. Save one once with: xcrun notarytool store-credentials $PROFILE (MAC-APP.md says how), then run this again."

xcodegen generate --spec ios/project.yml --project ios >/dev/null

# The team and icon set the build uses (from Private.xcconfig when it sets them). Neither is printed.
SETTINGS="$(xcodebuild -project "$PROJECT" -scheme "$SCHEME" -configuration Release -showBuildSettings 2>/dev/null)"
setting() { printf '%s\n' "$SETTINGS" | awk -v key="$1" '$1 == key && $2 == "=" { sub(/^[^=]*= /, ""); print; exit }'; }
TEAM="$(setting DEVELOPMENT_TEAM)"
[ -n "$TEAM" ] || stop "CMS_TEAM is not set. Put your team ID in ios/Private.xcconfig (CMS_TEAM = ABCDE12345), then run this again."
# Only a Developer ID Application certificate of that team (its name ends in "(TEAM)").
IDENTITIES="$(security find-identity -v -p codesigning 2>/dev/null || true)"
printf '%s\n' "$IDENTITIES" | grep "Developer ID Application" | grep -F "($TEAM)\"" >/dev/null \
  || stop "No Developer ID Application certificate of your team (CMS_TEAM) is in your keychain. Create one in Xcode (Settings, Accounts, your team, Manage Certificates, the add button, Developer ID Application), then run this again."
ICON="$(setting ASSETCATALOG_COMPILER_APPICON_NAME)"
ICONSET="ios/Sources/Assets.xcassets/$ICON.appiconset"
grep -Eq '"idiom" *: *"mac"' "$ICONSET/Contents.json" 2>/dev/null \
  || stop "The icon set named by CMS_APP_ICON has no Mac sizes, so the Mac app would have no icon. Add them once with: ios/mac-icon-sizes.sh $ICONSET. Then run this again."

rm -rf "$WORK"
mkdir -p "$WORK" "$OUT"

echo "Building and signing the Mac app…"
xcodebuild -project "$PROJECT" -scheme "$SCHEME" -configuration Release \
  -destination 'generic/platform=macOS' -archivePath "$WORK/$SCHEME.xcarchive" -allowProvisioningUpdates archive
xcodebuild -exportArchive -archivePath "$WORK/$SCHEME.xcarchive" -exportOptionsPlist ios/MacExportOptions.plist \
  -exportPath "$WORK/export" -allowProvisioningUpdates

APP="$(find "$WORK/export" -maxdepth 1 -name '*.app' -print -quit)"
[ -n "$APP" ] || stop "The export made no app. Read the messages above for why."
# The app is built as CaseManagementMac.app; people see it by its display name. A slash cannot
# be in a file name, so it becomes a dash. (Renaming does not touch the signature.)
NAME="$(/usr/libexec/PlistBuddy -c 'Print :CFBundleDisplayName' "$APP/Contents/Info.plist")"
SAFE_NAME="${NAME//\//-}"
if [ "$(basename "$APP")" != "$SAFE_NAME.app" ]; then
  mv "$APP" "$WORK/export/$SAFE_NAME.app"
  APP="$WORK/export/$SAFE_NAME.app"
fi
codesign -dv "$APP" 2>&1 | grep -q "Authority=Developer ID Application" \
  || stop "The app is not signed with a Developer ID Application certificate. Check the team in Xcode, Settings, Accounts."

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
echo "Done: $ZIP is signed, notarized and stapled. Attach it to the GitHub release."
