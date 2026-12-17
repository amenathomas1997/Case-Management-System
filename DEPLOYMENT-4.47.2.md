# Release 4.47.2 — December 17, 2026

Web 4.47.2. Apps 4.47.2 (iPhone and Mac build 82, Android version code 34): the version number, and the Mac changes already committed after 4.47.1 (its file name, and call recording that no longer changes the Mac's sound). No database change: the database stays at 4.45.0.

**Why.** On 2026-12-17 the owner reported that AI features other than case notes and recording did not work on the Mac. The live site's AI usage table showed two progress reviews that failed and one case briefing that was cut off, minutes earlier. The fault was on the server, so every client could meet it.

**Cause.** The default model, `claude-sonnet-5`, reasons before it answers when a request does not say otherwise, and the reasoning counts against `max_tokens`. The site set `max_tokens` for the answer alone (1,400 for a progress review, 700 for the voice assistant), so it could be spent before any text was written. Case notes have larger limits. The tests did not show it: their stand-in AI answered in the OpenAI shape and never reasoned.

**What changed (`public/inc/ai.php`)**
- `ai_anthropic_request()`: for Claude 5 models, 4,000 tokens on top of the room for the answer, and `output_config.effort` "low". Older models are sent exactly what they were sent before.
- A reply with no text because the limit was reached says so, and one line without any content goes to the error log.
- Tests: `tests/v4472_cases.php`, with a stand-in that spends 2,500 tokens on reasoning first.

**Known limits**
- The fix was not tried against the real AI service before release; it follows Anthropic's published behaviour for these models.
- The reasoning is billed as output, as it was before. The effort setting keeps it short.
- Other providers' reasoning models are not changed.
- The recording fixes of 2026-12-15 are not in this release.
