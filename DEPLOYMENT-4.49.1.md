# 4.49.1: Android label scanner, and the AI wording warning on the older drafts in the apps

**Why.** 4.49.0 left two small gaps in the apps, both named in its notes. The owner asked on 2026-12-31 for both to be built, which included approving a barcode library for Android.

## What changed

**1. Equipment label scanner on Android**
- "Scan an equipment label" on the Equipment screen, in the same place and under the same conditions as on the iPhone (a 4.49 server and the equipment permission). It reads QR codes only, on the phone, and takes nothing from a code but the item number of this system's own equipment label (a web address whose path ends `equipment.php` with one numeric `scan` value). It never opens an address. A label is said once and the item's page opens; anything else is said once per code and scanning goes on.
- Libraries: AndroidX CameraX 1.7.0 (camera2, lifecycle, view) and ZXing core 3.5.4, all Apache 2.0. No ML Kit and no Google Play services, so another organisation can build the app with open libraries only. ZXing is held at 3.5.4 (November 2025) rather than the release of 2026-12-19, which was twelve days old.
- The app now names the camera permission. It is asked for only when staff choose "Scan an equipment label" or "Take a photo". Every camera feature is marked not required, so no device is dropped from the store's list. Because Android will not open the phone's camera app for an app that names the permission without having it, "Take a photo" also asks the first time; a refusal says so and offers the photo library or a file. This replaces the 4.45.0 note that the app holds no camera permission.
- The release bundle grows from about 7.0 MB to about 8.3 MB.

**2. The AI "words to change" warning on the older drafts, in the iPhone, Mac and Android apps**
- Since 4.48.1 and 4.48.2 the server has told the apps which of he, him, his, she, her or hers a draft still uses. The apps now show it, and say it once with the result, on: Clean up with AI, Format with AI, the case summary, a report's personal message, barriers and recommendations, and the device justification. The display is the one 4.49.0 gave the newer drafts.
- Format with AI carries its warning at the end of its message, not in a field of its own; the apps take it from there.

**3. Website**
- The privacy notice, in English and Spanish, names the Android app in its apps section and says what it asks to use: the camera (a document photo or a label, nothing kept from a label), the microphone, and notifications.
- No other website change, and no database change.

## Tests
- Android: `V4491Test.kt` (11 tests, including a real QR picture decoded), and the three older tests that said the app had no scanner or camera permission.
- `tests/ios_api_regression.py`: five Android scanner checks, and warning checks for both platforms.
- `tests/v441_cases.php`: the privacy notice's heading.

## Known limits
- Nothing was run on a device. The camera preview, reading a real label, the permission question (also for "Take a photo") and what TalkBack says are unproven until a tester tries them.
- Letters, the AT evaluation report and worksite recommendations say their warning once in the apps but do not show it on screen.
- The Play Console's data safety form should now mention the camera; `android/PLAY_STORE.md` has the wording.
