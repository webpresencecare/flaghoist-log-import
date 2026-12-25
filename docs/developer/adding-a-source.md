# Adding a source

Another plugin can add an import source without touching this one, with the `flaghoist_log_import_sources` filter.

```php
add_filter(
	'flaghoist_log_import_sources',
	function ( $sources ) {
		$sources['myblog'] = array(
			'label'      => __( 'My old blog (JSON)', 'my-plugin' ),
			'publisher'  => null,                 // null: chosen explicitly, onto a network whose protocol is "Other".
			'runner'     => 'My_Blog_Import_Runner',
			'extensions' => array( 'json', 'zip' ),
			'file_help'  => __( 'the export.json from the blog\'s tools', 'my-plugin' ),
			'what'       => __( 'posts and their pictures', 'my-plugin' ),
			'path'       => true,                 // Also accept a path on the server.
		);
		return $sources;
	}
);
```

Ignored (never fatal): a key that is not 2 to 30 characters of `[a-z0-9_]`, a missing label, a runner class that does not exist
or lacks one of the five methods, and any attempt to replace a built-in source. `publisher` is `null` for a source with no
protocol of its own (like X / Twitter), or the protocol string that identifies it (`bluesky`, `fediverse`, `linkedin`,
`facebook`).

## The runner contract

A runner is a class with five static methods, the same as the built-in runners:

```php
class My_Blog_Import_Runner {

	/** Reads the file, builds the job's queue. @return string|WP_Error Job id. */
	public static function prepare( $path, $account_id, $owns_file = false, $options = array() ) {}

	/** Counts and lists what the import would do, writes nothing. @return array|WP_Error */
	public static function dry_run( $id ) {}

	/** Processes part of the queue within $budget seconds. @return array|WP_Error The job's state summary. */
	public static function run( $id, $budget = 20, $wait_on_limit = false ) {}

	/** Stops the job and removes what it copied that nothing uses. @return array|WP_Error */
	public static function cancel( $id ) {}

	/** The report: counts, notes, failures. @return array */
	public static function summary( array $state, array $queue ) {}
}
```

Rules every source follows:

- write only through the Flaghoist Log's archive API, inside `flaghoist_log_archive_begin_batch()` / `_end_batch()`;
- give each item the platform's real id as `remote_post_id`, so a second run (and posts that got onto the timeline another way) are
  recognised;
- never invent a date: skip and list an item without a believable one;
- fetch from the web only with ``Http`` (safe requests, GET, read only), and cache in the job what a resume
  would ask again;
- make an entry private when the platform says it was not public, with the reason in the item (the item's `audience`);
- keep the job resumable: process in small chunks and save the queue after each.

The admin screen, the progress bar, the report and `wp flaghoist-log-import run --source=myblog` work for the new source
without further code.
