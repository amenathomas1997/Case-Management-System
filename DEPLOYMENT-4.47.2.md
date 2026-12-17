# Release 4.47.2 — December 17, 2026

Web 4.47.2. Apps 4.47.2 (iPhone and Mac build 82, Android version code 34): the version number, and the Mac changes already committed after 4.47.1 (its file name, and call recording that no longer changes the Mac's sound). No database change: the database stays at 4.45.0.

**Why.** On 2026-12-17 the owner reported that AI features other than case notes and recording did not work on the Mac. The live site's AI usage table showed two progress reviews that failed and one case briefing that was cut off, minutes earlier. The fault was on the server, so every client could meet it.

**Cause.** The default model, `claude-sonnet-5`, reasons before it answers when a request does not say otherwise, and the reasoning counts against `max_tokens`. The site set `max_tokens` for the answer alone (1,400 for a progress review, 700 for the voice assistant), so it could be spent before any text was written. Case notes have larger limits. The tests did not show it: their stand-in AI answered in the OpenAI shape and never reasoned.

**What changed (`public/inc/ai.php`)**
- `ai_anthropic_request()`: for Claude 5 models, 4,000 tokens on top of the room for the answer, and `output_config.effort` "low". Older models are sent exactly what they were sent before.
- A reply with no text because the limit was reached says so, and one line without any content goes to the error log.
- Tests: `tests/v4472_cases.php`, with a stand-in that spends 2,500 tokens on reasoning first.

**Known limits**
- The fix was not tried against the real AI service before release; it was tried on the live site straight after (below).
- The reasoning is billed as output, as it was before. The effort setting keeps it short.
- Other providers' reasoning models are not changed.
- The recording fixes of 2026-12-15 are not in this release.

**CI (2026-12-17).** Run 50154455513 on commit f46952e: the PHP 8.1 + MariaDB suites and the Android job passed. The optional iOS and Mac job never started: GitHub had no Mac free ("not acquired by Runner"). It was run again; its result is not recorded here.

**Published (2026-12-17).** Tag `v4.47.2` on commit f46952e. GitHub release, marked latest, with `cms-update-4.47.2.zip` (391 files, SHA-256 starting f9c493fc4ae4828e), its signature (valid with the built-in public key) and `cms_dist-4.47.2.tar.gz` (480 entries, no config, key or .env file).

**Deployed to the live site (2026-12-17, 15:08 Central), at the owner's request.**
- **Before:** the live files equalled tag v4.47.1, except the five a site owns (`.htaccess`, three icons, `updates.json`). Database dump (108 tables, complete) and archives of the website and scheduled-job folders in the private folder, `deploy-4.47.2-20261217-150641` or the folder of that minute.
- **Installed with the site's own updater** from the server's command line: 4 files replaced, nothing removed. The 4.47.1 files are in `backup-4.47.1-to-4.47.2-20261217-150804.zip`.
- **After:** the live files equal tag v4.47.2 with the same five exceptions; `health.php` reports 4.47.2 and ok; the public pages answer 200.
- **AI model changed at the owner's request** from the default to `claude-opus-5-5` (that site's setting only; the default for other sites is unchanged). Tried with made-up text through `ai_generate()`: a progress review (limit 1,400) answered in full in 12 seconds, a voice answer (700) in 2, and a long plan (4,096) in 44.
- **Not checked:** nobody has yet run an AI feature in an app or on a page since the install.
