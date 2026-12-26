# Command line

For large exports, or to import without a browser tab open, use WP-CLI on the server. On a multisite network add `--url=` for
the site. Files must be inside the folder that holds WordPress's folder (one level above WordPress), or inside the uploads
folder. A job runs one step at a time: the command waits for none and refuses while the Import screen is running a step of
the same job.

## `wp flaghoist-log-import run <file> --account=<id>`

Imports one export onto one account (find account ids in Flaghoist → Log settings → Accounts). It always shows the dry run first
and asks before writing, unless `--yes` is given. It can be stopped (Ctrl+C) and continued with `resume`.

| Option | For | What it does |
|---|---|---|
| `--source=<source>` | all | `bluesky`, `linkedin`, `facebook`, `facebook_activity`, `mastodon`, `friendica` or `x`. Not needed when the account's network protocol says it (Bluesky, LinkedIn, a Facebook export, a Mastodon archive); needed for `friendica`, `facebook_activity` and `x`. |
| `--dry-run` | all | Only report what would happen. |
| `--yes` | all | Do not ask before importing. |
| `--no-reposts` | Bluesky, Mastodon | Leave reposts and boosts out (they are imported by default). |
| `--no-link-cards` | LinkedIn, X | Do not build link cards (the slow part; built by default). |
| `--no-linkedin-pages` | LinkedIn | Do not read LinkedIn's public pages: the export's data only. |
| `--include-direct` | Mastodon | Also import direct messages, as private entries. |
| `--timezone=<zone>` | Facebook Page | The collector browser's time zone, e.g. `Europe/Paris`, when the file does not record it. |
| `--before=<YYYY-MM-DD>` | Facebook Page | Only rows of days before this one. |
| `--page=<name>` | Facebook Page | The Page's name as the rows write it, when it cannot be read from them. |
| `--update-text` | Facebook Page | Refresh the text of entries already on the timeline from a newer collector file. |

```bash
wp flaghoist-log-import run /path/to/repo.car --account=12 --dry-run
wp flaghoist-log-import run /path/to/twitter-archive --account=13 --source=x
wp flaghoist-log-import run /path/to/mastodon-archive.zip --account=14 --yes
wp flaghoist-log-import run /path/to/friendica.backup --account=15 --source=friendica
```

## Other commands

| Command | What it does |
|---|---|
| `wp flaghoist-log-import jobs` | Lists the import jobs on this site with their status. |
| `wp flaghoist-log-import resume <job>` | Continues a job that was stopped or paused. |
| `wp flaghoist-log-import cancel <job>` | Cancels a job and removes the pictures it copied that no post uses. Its files stay until `delete`. |
| `wp flaghoist-log-import delete <job>` | Deletes a job's files (the uploaded export and caches: private data); an unfinished job is cancelled first. Entries already imported stay. |
| `wp flaghoist-log-import facebook-links <file>… --account=<id>` | Fills Facebook addresses and audiences from collector files: see [Facebook: the Activity log collector](facebook-collector.md). |
