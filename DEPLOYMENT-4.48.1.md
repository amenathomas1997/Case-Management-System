# Release 4.48.1 — December 29, 2026

Web 4.48.1. The apps change only their version number: iPhone and Mac 4.48.1 (build 84), Android 4.48.1 (version code 36); they were not rebuilt for this release. No database change: the database stays at 4.45.0.

**Why.** On 2026-12-29 the owner asked that AI case notes never use he, him, his, she, her or hers, and always say "the client" and "the clinician".

**What changed**
- `public/inc/ai.php`: `ai_neutral_rule()` (the instruction), `ai_gendered_words()` (finds he, him, his, himself, she, her, hers and herself as whole words), `ai_gendered_warning()` and `ai_run_neutral()`. `ai_run_neutral()` adds the rule; when the reply still has one of the words, and the first reply took under 25 seconds and an AI call is left, it asks once more naming the words, and keeps the reply with fewer.
- Where it is used: the structured note generator (`ai_generate_case_note`, website, apps and recordings), Format with AI (`note_format_ai`), the note clean-up (Draft with AI, website and the apps' `ai_draft` note), and the condensed parts of a long recording (rule only).
- What staff see when words are left: first among the structured note's questions (all platforms), at the end of Format with AI's message (all platforms), in the website clean-up's message, and in a new `warning` field of the apps' note clean-up reply, which the current apps do not show yet.
- Not changed, by the owner's request covering case notes only: reports, letters, progress reviews, summaries and the other AI tools.
- `public/inc/tech_assessments.php`: an assessment date in a later year is told "cannot be in the future" (it was told to be a valid date from 2000 onwards). Found because the tests ran on December 29, three days before a new year.

**Tests.** `tests/neutral_pronoun_cases.php` (7 checks, with a stand-in for the AI service in Anthropic's reply shape). `tests/v442_cases.php` and `tests/v446_cases.php` now expect the rule at the end of the note generator's instructions.

**Known limits**
- A gendered word inside a quotation or a name the notes give (for example a product name that is exactly "Her") is changed or flagged like any other.
- The apps' note clean-up gets the second try, but shows no warning until the apps are updated.

**Release record (2026-12-29)**
- Commit 51b363b, tag v4.48.1. GitHub checks: the website (PHP 8.1 + MariaDB) and Android jobs passed. The optional iPhone and Mac job was not started for lack of a Mac runner and was queued again; the apps change only their version number.
- Published as the latest GitHub release. Installed on the live site at 12:38 Central with the site's own updater over SSH, after a verified backup (database dump of 108 tables, docroot and cron) in the private folder's deploy-4.48.1 folder of that minute. The updater replaced 9 files and removed none; its own backup is backup-4.48.0-to-4.48.1-20261229-123810.zip. Afterwards every file equals the tag except the five the site owns; health.php reports 4.48.1 and the database ok.
- Tried on the live site with made-up notes that said he, his, him and she, with the live model (claude-opus-5-5): the structured note, Format with AI and the note clean-up each came back with none of those words on the first try ("the client's mother", "the clinician showed the client"), in 5.0, 4.5 and 3.5 seconds. Those three AI calls are counted in the AI usage under user 1. Nothing was saved.
