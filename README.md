# Ask Tharoor — box version

Ask a question, or paste plain prose, and receive a disquisition in the
erudite manner of Shashi Tharoor. An affectionate parody and tribute —
no answer here is his, and none should be quoted as such. Plus a daily
word of the day and a shared archive of past exchanges.

This is the server-side replacement for the Muse artifact `ask-tharoor`,
which ran on platform inference and drew on the owner's Muse tokens.
This version calls OpenRouter server-side, so it uses the owner's
OpenRouter key instead. Same behaviour, same wording, same archive —
the live word and the three exchanges were migrated from the artifact
(see `data/words.json`, `data/exchanges.json`).

## Files

- `index.html` — the page (word plate, Ask / Tharoorify tabs, archive)
- `tharoor.php` — backend: the seven actions, OpenRouter chain, word store
- `fonts/` — Playfair Display + Newsreader woff2, self-hosted (no Google
  Fonts at runtime)
- `data/` — `words.json` (one word per day, `date_key` UNIQUE) and
  `exchanges.json` (shared archive, newest 30 shown). Created
  automatically; must be writable by the web server.

## Endpoints (`tharoor.php?action=...`, JSON in/out)

| Action | Method | Body | Notes |
|---|---|---|---|
| `getState` | GET | — | current word + newest 30 exchanges |
| `askQuestion` | POST | `{"input": "..."}` | max 1000 chars |
| `tharoorify` | POST | `{"input": "..."}` | max 4000 chars |
| `simplify` | POST | `{"input": "..."}` | max 4000 chars, lofty prose → plain English |
| `refreshWordOfDay` | GET/POST | `{"force": true}` optional | no-op if today's word exists; `force` replaces it in place |
| `deleteExchange` | POST | `{"id": 12}` | removes one archive row |
| `clearHistory` | POST | — | empties the archive |

Rate limit: 20 generations per IP per hour (file-based, fails open),
same approach as `palm.php`. Errors are honest: busy, not-configured,
or "The muse was uncharacteristically speechless (failed after 3
attempts)."

## Model route

Primary `openrouter/free`, then free fallbacks
`nvidia/nemotron-3.5-super-vl:free`, `meta/muse-ember-1.1:free`,
`nvidia/nemotron-3-nano-omni-30b-a3b-reasoning:free`. Up to 3 attempts,
one model per attempt; an empty answer counts as failure and is
retried. Reasoning is disabled on every call. Structured JSON output
is requested and parsed, falling back to the raw text when the parse
fails but the text is real (answers only — the word needs all five
fields, so a bad word JSON is a failed attempt). The word is validated
against minima (word/pronunciation/part of speech ≥ 2 chars, meaning
≥ 10, example ≥ 20) and against an avoid-list of the last 60 words,
with one retry naming the repeat. Timeouts: 60 s (word), 90 s (answer).

## Deploy (tharoor.socialnews.xyz)

1. Create subdomain `tharoor.socialnews.xyz` in Plesk.
2. Clone this repo into its docroot (Plesk docroot is never empty —
   clone/copy over the default index.html):
   `git clone https://github.com/agk4444/tharoor-app.git .`
   Later updates: `git pull` in the same directory. Note: `data/` holds
   live state on the box; the seeded files are tracked, but no later
   commit touches them, so `git pull` stays clean.
3. Make `data/` writable by the web server (it is created automatically
   if missing, but check the first request succeeds).
4. If the page misbehaves, add `ModPagespeed off` to `.htaccess` (same
   as the palm app).
5. OpenRouter key: nothing to do if the WordPress option
   `wprag_openrouter_key` is set — `tharoor.php` reads it via
   `wp-config.php`, same as palm/agama/sanatana/vemana. Otherwise put
   `config.php` next to `tharoor.php`:
   `<?php define('OPENROUTER_API_KEY', 'sk-or-...');`
   Or set the `OPENROUTER_API_KEY` environment variable. Never put the
   key in a file that is committed.
6. Daily word refresh — Plesk scheduled task (cron), once a day around
   6:29 AM ET:
   `curl -s "https://tharoor.socialnews.xyz/tharoor.php?action=refreshWordOfDay"`
   Set the time in the server's local timezone: 06:29 if the box runs
   America/New_York, 11:29 if it runs UTC (check with `date`). The
   endpoint is idempotent — a second run the same day is a no-op. The
   page also generates the word lazily on first visit if it is missing,
   so the cron is a warm-up, not a hard requirement. (The artifact's
   own word cron stays until this box version is live; remove it after.)

## First live test (on the box — the key lives there, so the model call
## could not be tested while building)

1. Open `https://tharoor.socialnews.xyz/` — the word plate should show
   today's word (seeded: kakistocracy, Dec 17) and the archive should
   show the three migrated exchanges.
2. `curl "https://tharoor.socialnews.xyz/tharoor.php?action=getState"`
   — JSON with `word` and `history`.
3. Ask a question in the page — an answer should appear in 2-4
   paragraphs, and the exchange should land in the archive.
4. Tharoorify a sentence — same check.
5. `curl -s "https://tharoor.socialnews.xyz/tharoor.php?action=refreshWordOfDay" -X POST -H 'Content-Type: application/json' -d '{"force":true}'`
   — replaces today's word with a fresh one (a new word, not a repeat
   of the last 60).
6. Delete one archive row (trash icon) and confirm it disappears;
   Clear history asks twice before emptying.
7. If an answer fails, check `data/tharoor-errors.log` — it records
   which model failed and what it returned.

## Notes

- No database, no login. History is shared/global on purpose — do not
  split it per visitor.
- The word is one per America/New_York calendar day. The date shown on
  the plate is the word's date in ET.
- Migration note: the artifact's `getState` exposed only the current
  word, so only one word (kakistocracy, Dec 17) could be carried over;
  the earlier word is not recoverable from the artifact. The three
  exchanges (ids 1-3) migrated whole.
- The live model call could not be tested from the build machine (no
  OpenRouter key there by design). If the first live answer fails, the
  error log plus the model chain above are the first things to check.
