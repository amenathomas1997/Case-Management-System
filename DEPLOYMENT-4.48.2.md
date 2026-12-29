# Release 4.48.2 — December 29, 2026

Web 4.48.2. The apps change only their version number: iPhone and Mac 4.48.2 (build 85), Android 4.48.2 (version code 37); they were not rebuilt for this release. No database change: the database stays at 4.45.0.

**Why.** On 2026-12-29, after 4.48.1 gave AI case notes the rule, the owner asked for the same in reports and letters: never he, him, his, she, her or hers, always "the client" and "the clinician".

**What changed**
- `public/inc/ai.php`: `ai_neutral_doc_rule()`, the rule worded for documents. It keeps the [CLIENT] tag where a prompt gives one, says "you" is right in a letter written to the client, and calls anyone else by name, tag or role. `ai_run_neutral()` takes a new `$document` flag that picks this rule for the first try and the second, and `ai_gendered_warning()` gives the document wording (change it to the client's name, "the client" or "the clinician" before you use it).
- Where it is used (all with the second try and the warning): `report_ai_cover_note`, `report_ai_sections` (barriers and recommendations), `report_ai_narrative` (outcome, funder and business summary; these send counts only), `worksite_ai_recommendations`, `device_justification_ai`, `eval_ai_draft` (AT evaluation report), `case_summary_ai`, `letter_ai_draft` (every letter type) and `amendment_ai_draft`.
- What staff see when words are left: the website's message after the draft (report, letters, amendment request, procurement, accommodations, client case summary, and a separate message on the funder, outcome and business summary pages). In the apps, the evaluation report, worksite, letter and amendment messages end with it; the report cover note, sections, device justification and case summary replies carry a new `warning` field that the current apps do not show yet.
- Not changed, as the request named reports and letters: progress reviews, briefings, goal suggestions, AT service record drafts and portal homework help.

**Tests.** `tests/neutral_pronoun_cases.php` gains 3 checks: the document rule's wording; all nine drafters get the document rule in both tries, ask once more naming "he, his" and keep the clean draft (eight when the test database has no tech assessment); and a draft that stays gendered is kept with the document warning, which ends the evaluation report's message.

**Known limits**
- As with case notes, a gendered word inside a quotation or a name the facts give is changed or flagged like any other.
- The four app replies with only a `warning` field show no warning until the apps are updated.

**Release record (2026-12-29)**
- Commit 2bde0d0, tag v4.48.2. GitHub checks: the website (PHP 8.1 + MariaDB) and Android jobs passed. The optional iPhone and Mac job was not started for lack of a Mac runner and was queued again; the apps change only their version number.
- Published as the latest GitHub release. Installed on the live site at 16:36 Central with the site's own updater over SSH, after a verified backup (database dump of 108 tables, docroot and cron) in the private folder's deploy-4.48.2 folder of that minute. The updater replaced 20 files and removed none; its own backup is backup-4.48.1-to-4.48.2-20261229-163636.zip. Afterwards every file equals the tag except the five the site owns; health.php reports 4.48.2 and the database ok.
- Tried on the live site with made-up facts that said he, his, him, she and her, with the live model (claude-opus-5-5): the report cover note, barriers and recommendations, worksite recommendations and the amendment request letter each came back with none of those words on the first try ("the client's mother", "the clinician also introduced the rotor"), in 6.8, 3.6, 9.3 and 6.1 seconds; the [CLIENT] and [COUNSELOR] tags were kept and the amendment letter's names were put back. Those four AI calls are counted in the AI usage under user 1. Nothing was saved.
