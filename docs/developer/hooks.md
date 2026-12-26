# Hooks reference

| Filter | Value | Default |
|---|---|---|
| `flaghoist_log_import_sources` | `array $sources` (key → source) | The built-in sources. Adds a source; see [Adding a source](adding-a-source.md). |
| `flaghoist_log_import_allowed_roots` | `string[] $folders` | The folder that holds WordPress's folder (`dirname( ABSPATH )`) and the uploads folder (`wp_upload_dir()['basedir']`). Server paths given to an import must be inside one of them. |
| `flaghoist_log_import_read_limit` | `int $bytes` | About a fifth of the free memory: the largest file read whole in one request (larger exports: WP-CLI). |
| `flaghoist_log_import_retry_delays` | `int[] $seconds` | `[ 2, 6 ]`: waits between attempts when a Bluesky picture download fails. |
| `flaghoist_log_import_update_checks` | `bool $enabled` | `true` unless the plugin folder is a git working copy. |

The importer writes through Flaghoist Log's archive API, which fires
`flaghoist_log_archived_post_inserted` for every imported post and `flaghoist_log_archive_batch_ended` after each batch.
