# Architecture

Flaghoist Log Import requires Flaghoist Log and writes **only** through its public archive API
(`flaghoist_log_insert_archived_post()`, `flaghoist_log_find_post_by_remote()`, `flaghoist_log_update_archived_post()`,
`flaghoist_log_archive_begin_batch()` / `_end_batch()`, `flaghoist_log_find_network_by_key()`). It never writes the timeline's
tables or meta directly, never creates a network or an account, and never sends anything.

**Names in the code.** Two things have one name on the screens and another in the code, in Flaghoist Log and so here. The
**timeline** is `wall` in the code: the adapter class `Wall` (`includes/class-wall.php`, the one place that talks to
Flaghoist Log), `Facebook_Links::wall_posts()`. A **project** is a `workspace`: an account's `workspace_id`, as Flaghoist Log
gives it. Flaghoist Log's names are stored on sites and used by other plugins, so they stay, and this plugin follows them.

## Sources, readers and runners

A **source** (`Sources`) is a registry entry: a key, a label, the protocol that selects it (or none), the
runner class, the accepted file extensions, the help texts, and whether a server path is accepted. Built in:

| Key | Protocol | Reader / mapper | Runner |
|---|---|---|---|
| `bluesky` | `bluesky` | `Car_Reader` (streams the CAR, walks the Merkle Search Tree), `Cbor` (bounds-checked DAG-CBOR), `Bluesky_Mapper` | `Bluesky_Runner` (+ `Bluesky_Resolver`: data server lookup, blob download with CID check, `getPosts`) |
| `x` | none (chosen explicitly) | `X_Mapper` (folder, `.zip` or `tweets.js`) | `X_Runner` |
| `facebook` | `facebook` | `Facebook_Mapper` (JSON export, mojibake repaired) | `Facebook_Runner` |
| `facebook_activity` | `facebook` (chosen explicitly) | `Facebook_Activity_Mapper` (collector rows) | `Facebook_Activity_Runner` |
| `linkedin` | `linkedin` | `Linkedin_Mapper` (CSV quirks), `Linkedin_Reader` (public pages, paced, cached) | `Linkedin_Runner` |
| `mastodon` | `fediverse` | `Mastodon_Mapper` (ActivityPub `outbox.json`) | `Mastodon_Runner` (+ `Mastodon_Resolver`: originals via the Mastodon API, else ActivityPub) |
| `friendica` | `fediverse` (chosen explicitly) | `Friendica_Mapper` (streams NDJSON; never decodes the account line) | `Friendica_Runner` |

A mapper is pure: file in, normalised items out (the archive API's item shape). A runner owns a **job**.

## Jobs

`Job` keeps each import in `uploads/flaghoist-log-import/<random id>/` (with an empty `index.php`):

- `queue.json`: what to import, fixed when the job is prepared;
- `state.json`: source, account, options, the cursor, counters, notes and problems (each item `done`, `duplicate`, `skipped` or
  `failed` with its reason), the ids of the posts it created; rewritten after every chunk;
- `cache.json`: everything fetched from the web (pictures already stored, originals looked up), so a resume never asks twice;
- the uploaded file, when the job owns it.

Everything stays until the person deletes the job (Import screen, or `wp flaghoist-log-import delete <job>`): cancelling or
finishing keeps the files, so a report can be read and an import resumed. The Import screen warns that these files hold
private data in the uploads folder, which the web server can serve if an address is guessed. The folder's random name
(64 bits) is the protection; the `.htaccess` written there is an extra that not every server reads
([Getting started, Server configuration](../user/getting-started.md#server-configuration)). Uninstalling the plugin deletes
every job folder (entries already imported stay on the timeline).

Runners process the queue in small chunks, in chronological order (a thread's parent exists before its reply), inside archive
batches, within a time budget per call: the Import screen calls the REST route `flaghoist-log-import/v1/jobs/<id>/run`
repeatedly (one step at a time per job, a lock stops two at once); WP-CLI loops until done. A job can be stopped at any point and resumed.

## Outgoing requests

``Http`` makes every request: `wp_safe_remote_get()` only (export files point at arbitrary hosts), GET only,
a size cap, the importer's own user agent, HTTP errors turned into readable messages with the status in the error data. A
429 pauses the job (the admin screen restarts it by itself); LinkedIn stops being asked after 5 refusals in a row. No credential
of any account is ever used.

## Duplicates and dates

Each item carries the platform's id in the shared format (AT URI, ActivityPub URI, X id, LinkedIn URN, a hash for Facebook,
whose export has no ids), so the Flaghoist Log's duplicate index recognises posts already on the timeline, whichever way they got there.
Dates must be believable; an item without one is skipped and listed, never dated "now".

## Privacy rules applied by the runners

Facebook: only a plain "Public" audience is public (the audience comes from the collector). Mastodon: followers-only →
private, direct messages left out unless asked for. LinkedIn: `MEMBER_NETWORK` visibility is public, anything else private.
Friendica: private items private. A private entry carries the item's `audience` with the reason.
