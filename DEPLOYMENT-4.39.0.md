# Release 4.39.0 — November 27, 2026

Web 4.39.0, iPhone app 4.39.0 (build 70), Android app 4.39.0 (version code 23). Database change: migration mig_4.39.0.sql (one new table, one new column on users); the database goes to 4.39.0.

**Not deployed with deploy.sh.** It is published as the GitHub release v4.39.0, and an administrator installs it with Administration, Software update. The phone apps are built from this tag.

**Why.** Audit item C4 (PARITY-AUDIT-2026-11-19.md): a staff member who signs in to the website only with Microsoft could not use either phone app. It was the one item left after the parity work, kept for its own release and security review.

**Nothing to change in Microsoft (Entra).** Microsoft still returns to the website's own sso.php. The website then hands the result to the app that started the sign-in.

**How it works**
1. The app makes a one-time secret (PKCE) and opens the website's Microsoft sign-in in the phone's sign-in browser. On iPhone the sheet keeps no cookies afterwards; on Android it is a Custom Tab.
2. Microsoft always asks for the password (and the organisation's own two-step check) for a phone-app sign-in. When the auth_time claim is set up, the website checks that it really did.
3. The website applies all its usual rules: deactivated accounts, people outside the organisation, an account linked to another Microsoft identity, and a browser handed to a client.
4. A confirmation page in the browser names the person and the app: "Finish signing in to the app … Only continue if you just chose Sign in with Microsoft in the app on this phone." Continue hands the app a code; Cancel tells the app no.
5. The code lasts 2 minutes and works once, only with the app's secret. The app exchanges it for its usual 30-day session (API action sso_exchange). No website session is started on the phone.
6. A refusal comes back to the app in the website's own words and shows in the sign-in screen's error summary.

**Security decisions taken (coordinator, 2026-11-27)**
- **Attacker-started sign-ins.** An app's return address (its app ID) is a custom scheme that another app on the phone could also claim. An app-ID allow-list would not stop that on Android, so instead: Microsoft always asks for the password, and the confirmation page names the person and the app before anything is handed over. This is the recognised limit of app sign-in links (RFC 8252); verified https app links would remove it and can come later.
- **Revocation.** Signing a person out of the apps, deactivating them, resetting their password or two-step check, or changing an email that removes the Microsoft link cancels unused codes and blocks a confirmation page already open.
- **Limits.** Code exchanges: 20 failures per address in 15 minutes. Codes made: 30 per address in 15 minutes. Neither uses up the ordinary sign-in limits.
- **Content Security Policy.** Only the confirmation page allows its form to hand over to the app's own scheme (form-action 'self' <app id>:); every other page is unchanged. Checked in Chromium: with the old policy the hand-over is blocked, with the new one it goes through.
- **App IDs.** An app ID must be lower-case parts joined by dots (letters, digits, hyphens; no underscores). The Android build fails with a clear message otherwise; the iPhone app hides the button and shows the 4.36.0 hint.

**What changed**
- **Website:** sso.php app mode and the confirmation page; sso_exchange and sign_in_options.microsoft_app in api.php; the new table api_sso_codes and users.api_revoked_at; code clean-up in the daily cron; the staging scrub empties the new table; the audit log labels the new entries; MICROSOFT-SETUP.md has a "Phone apps" section.
- **iPhone:** "Sign in with Microsoft" below Continue when the server offers it; ASWebAuthenticationSession (private); a double tap cannot start two sign-ins; a cancel says nothing and returns VoiceOver to the button.
- **Android:** the same button; a Custom Tab; a small callback activity so the home-screen icon never closes the sign-in page (for example while approving in Authenticator); the "different server removes unsent items" question first; the sign-in survives a rotation; "Signing in…" is said once.
- **Older servers:** the apps show the 4.36.0 hint as before.

**Tests**
- tests/v439_cases.php: the app start, every failure kind, the confirmation page (CSRF, nonce, replay, time limits, revocation), the exchange (one use, wrong secret, expiry, rate limits, deactivation, case of the Microsoft ID), the Content Security Policy, the cron and the upgrade schema.
- iPhone: static and compiled checks in tests/ios_api_regression.py, including the RFC 7636 test vector.
- Android: V439Test (secret and challenge, the callback checks, the cancel logic, the manifest and build wiring).

**Not tested:** a live sign-in against a real Microsoft tenant on a real phone. That needs the organisation's own Entra account. Try it once after installing.

## Published (not deployed)

2026-11-28, from tag v4.39.0 (bdc6a94), after CI passed all three jobs.

**Before publishing**
- Three reviews (website security, iPhone, Android), then a second security review of the fixes.
- The second review caught that the website's Content Security Policy would have blocked "Continue to the app". The confirmation page now allows its own app's scheme, and a check in Chromium confirmed the old policy blocks the hand-over and the new one lets it through.
- The full suite passed: 3,590 checks, the browser check on 400 pages, the iPhone build with 0 warnings, and the Android build, tests and lint.

**The GitHub release v4.39.0 (latest, not a pre-release) carries:**
- the install bundle, built from a clean checkout of the tag
- the signed update package: 367 files, including the migration, signature verified
- Neither package has private files or former brand text.

**Rehearsed:** installed with the 4.38.0 updater onto a copy of a 4.38.0 site.
- The signature verified, the plan showed no problems, and the backup was made first.
- The database change applied (api_sso_codes and users.api_revoked_at; schema 4.39.0), and 17 files were replaced.
- The sign-in page then served 4.39.0.
- On that test layout the updater asked for the cron files to be copied by hand. The release notes say so for sites set up the same way.

**Still to try:** one real Microsoft sign-in from each phone app, against the organisation's own Microsoft account, after installing.

The live site stays as it is until an administrator installs it with Software update. The 4.39.0 phone apps are built from this tag.
