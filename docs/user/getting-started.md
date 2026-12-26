# Getting started

## Before importing

1. **Flaghoist Log** must be active.
2. **Add the account the posts belong to** (Flaghoist → Log settings → Accounts), on a network whose protocol matches the
   export: AT Protocol for Bluesky, Fediverse for Mastodon and Friendica, LinkedIn, Facebook; for X / Twitter, a network with the
   protocol "Other". An account you no longer use can be added as retired: imports go onto retired accounts too. The importer
   never creates a network or an account by itself.
3. **Fill in the account's handle** (e.g. `profile-name.bsky.social`, `profile-name@server.example`): the importer uses it to
   tell your own posts from other people's and to rebuild your threads. Mastodon and Friendica imports refuse an account whose
   handle does not match the archive.
4. **Make a backup** of the database and `wp-content/uploads`. An import is safe to repeat (nothing is ever imported twice),
   but a backup is the only way back from a mistake.

## Importing: Flaghoist → Import

1. **Import from**: choose the source. The account list then shows only the accounts that suit it.
2. **Import onto**: the account.
3. **Export file**: upload it (up to the size your server accepts, shown under the field), or, for a large archive, type its
   **path on the server** (a folder, a `.zip` or a file inside the folder that holds WordPress's folder, or inside the
   uploads folder).
4. **Options**, depending on the source: include your reposts and boosts; build link cards for shared links (the slow part);
   the time zone and an "only before" day for Facebook Page files; refresh texts from a newer collector file; import Mastodon
   direct messages as private entries.
5. **Read the file and show me what it would do.** Nothing is written yet: you see how many posts, replies, quotes, reposts and
   reactions the file holds, the date range, what is already on the timeline, how many pictures and pages would be fetched, and
   which posts would be private.
6. **Import these posts.** A progress bar follows the import. You can leave the page: the import keeps its place, and
   **Continue** picks it up later. A service that asks to slow down pauses the import, which restarts by itself.

At the end, a report lists what was imported, what was already there, and every post that was skipped or could not be imported,
with the reason. **Earlier imports** lists every import with its status; a report can be deleted when you no longer need it.

## Good to know

- **Nothing is imported twice.** Each post's platform id is checked against the timeline, including posts Flaghoist Outbound sent and posts
  you logged by hand. Running the same file again only adds what is new.
- **Dates are never invented.** A post without a believable date is skipped and listed, never dated "now".
- **Private stays private.** A post the platform says was not public (Facebook audiences other than Public, Mastodon
  followers-only posts, non-public LinkedIn posts, private Friendica posts) becomes a **private** log post. Review them with
  the Audience filter in Flaghoist → All log posts (see Flaghoist Log's documentation).
- **Copies of other people's posts** are kept only for the posts you answered, quoted or reposted, so the timeline still makes sense
  if the original disappears. They come from the export when it has them, otherwise from the original's **public** page
  (read only, no login).
- **Pictures** are copied into your Media Library with their alt text (or a default one). Videos are not imported.
- **Cancelling** an import removes the pictures it copied that no post uses.
- **The uploaded copy of your export and the import's files stay on the server until you delete the import** (Import
  screen, Delete; or `wp flaghoist-log-import delete <job>`), so you can read its report and resume it. They are in
  `wp-content/uploads/flaghoist-log-import/`, in a folder with an unguessable name, and they hold private data: your posts,
  private ones included, and copies of other people's posts. The web server can serve them if an address is guessed: delete
  the import once you have checked the timeline. The Import screen reminds you while imports exist. Files given by their server
  path are never deleted by the importer. For extra safety, block web access to that folder (below).

## Server configuration

Uploaded exports and job files live in `wp-content/uploads/flaghoist-log-import/` (on a network, a site other than the main
one uses `wp-content/uploads/sites/<site id>/flaghoist-log-import/`), in folders with unguessable names and an empty
`index.php`. The importer also writes an `.htaccess` there that refuses every file, but only Apache reads it: nginx ignores
it, and OpenLiteSpeed reads only rewrite rules from `.htaccess`, not `Require` or `Deny`. On those servers the unguessable
folder name is the only protection. To make sure nothing in it can ever be downloaded, block it on the web server:

Apache: usually nothing to do (the `.htaccess` needs `AllowOverride All`; the check below tells), or in the site
configuration:

```apache
<LocationMatch "^/wp-content/uploads/(sites/[0-9]+/)?flaghoist-log-import/">
	Require all denied
</LocationMatch>
```

nginx (in the site's `server` block):

```nginx
location ~ ^/wp-content/uploads/(sites/[0-9]+/)?flaghoist-log-import/ { deny all; }
```

Put it above every other `location ~` block (nginx uses the first regular expression that matches, so a rule for static
files or for `.php` placed earlier would win).

OpenLiteSpeed (also CyberPanel): add a rewrite rule to the `.htaccess` in the folder that holds WordPress, above
`# BEGIN WordPress`, then restart OpenLiteSpeed (WebAdmin, Graceful Restart), since
OpenLiteSpeed reads changed rewrite rules only after a restart:

```apache
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteRule ^wp-content/uploads/(sites/[0-9]+/)?flaghoist-log-import/ - [F,L]
</IfModule>
```

Or in OpenLiteSpeed's WebAdmin: Virtual Hosts, your site, Rewrite, Rewrite Rules (there the address starts with a slash:
`RewriteRule ^/wp-content/uploads/(sites/[0-9]+/)?flaghoist-log-import/ - [F,L]`), then Graceful Restart.

Check it: the address of the folder's `index.php`, for example
`https://example.com/wp-content/uploads/flaghoist-log-import/index.php`, must answer 403 Forbidden.

Large exports are easier to import by their **path on the server** than by upload. Paths are accepted only inside the folder
that holds WordPress's folder (one level above WordPress) and inside the uploads folder; a developer can change that list
with the `flaghoist_log_import_allowed_roots` filter. Uploads are limited by PHP's `upload_max_filesize` and `post_max_size`.
