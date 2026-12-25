# Flaghoist Log Import - Social Media Exports

Brings the posts you already made on social networks onto your **Flaghoist Log** timeline (which it requires), from the export files the platforms give you: years of posts, replies, quotes, reposts and reactions, with their pictures, link cards, threads and dates.

It is a one-off tool: import, check, then deactivate it if you like. It reads; it never posts anything to any network.

Requires WordPress 7.2, PHP 8.4 (with the zip extension for `.zip` exports) and Flaghoist Log 0.2.3 or later active on the same site. Independent plugin (shares nothing with other plugins; builds on Flaghoist Log through one adapter class, `includes/class-wall.php`).

## What it does

- **Sources**: Bluesky (`repo.car`), X / Twitter (the archive), Facebook (the profile's JSON export, and Pages through their Activity log), LinkedIn (the data export), Mastodon and any server writing the same ActivityPub archive, Friendica (the account backup). More may come later, depending on demand; other plugins can add a source (`docs/developer/adding-a-source.md`).
- **Flaghoist, Import** (`manage_options`): choose the account, then the source its network takes, then the file (upload) or its path on the server, and the options that apply. **A dry run first**: what the file holds, what is already on the timeline, what would be downloaded, what would be private. Nothing is written before you start.
- **Resumable**: a progress bar; stop at any time and continue later; rate limits are waited out. The jobs list shows every import with its report.
- **Never twice**: each post's platform id is checked through Flaghoist Log's duplicate index, so posts already on the timeline (logged by hand, published by Flaghoist Outbound, imported before) are skipped. Running a newer export only adds what is new.
- **Never invented dates**: a post without a believable date is listed, never dated "now".
- **Private stays private**: posts that were not public on their platform become private entries, with the reason, ready for Flaghoist Log's review.
- **Copies of the originals** of the posts you answered, quoted or reposted, from the export or from their public pages; **pictures** with their alt text, copied once; link cards, with the Wayback Machine for dead links.
- **The files stay until you delete the job**: the uploaded export and the job's caches (copies of other people's posts) are kept in the uploads folder, so a report can be read and an import resumed. The Import screen warns about them: the web server can serve them if an address is guessed; delete the job once the import is checked. What protects them is the folder's random name; the `.htaccess` the importer writes there is an extra that not every server reads. Which servers, and the rule to add on each: [Getting started, Server configuration](docs/user/getting-started.md#server-configuration).
- **Command line** for large exports: `wp flaghoist-log-import run <path> --account=<id>`, `resume`, `cancel`, `delete`, `jobs`, `facebook-links` (`docs/user/command-line.md`).
- **Facebook link collector** (`tools/facebook-link-collector.js`): a script you run in your own browser on Facebook's Activity log, to collect the real addresses and audiences the export leaves out (`docs/user/facebook-collector.md`).

## Data

| Kind | Name | Notes |
|---|---|---|
| Folder | `uploads/flaghoist-log-import/<16 hex>/` | One per job: `state.json`, `queue.json`, `cache.json`, the uploaded export; an empty `index.php`. Kept until the job is deleted; all deleted on uninstall. |
| Attachment meta | `_flaghoist_log_copied` = `import` (Flaghoist Log's marker), `_flaghoist_log_import_blob` (a Bluesky picture's blob id, to copy it once) | Pictures an import copied; Flaghoist Log deletes them with their entry when nothing else uses them. |
| Transients | `flaghoist_log_import_lock_<job>` (one step at a time), `flaghoist_log_import_release` (site transient, updates) | |
| REST | `flaghoist-log-import/v1`: `sources`, `accounts`, `jobs` (list; prepare by upload or path), `jobs/<id>` (read, delete), `jobs/<id>/run`, `jobs/<id>/cancel` | `manage_options` on the site. |

Entries themselves are Flaghoist Log's. Everything this plugin needs from Flaghoist Log goes through one adapter class, `includes/class-wall.php`: it writes entries through Log's archive API (the `flaghoist_log_*` functions), and calls Log's own classes for the rest (accounts and networks, link cards and copied pictures, reading posts and LinkedIn pages, quoted posts, names of meta keys and taxonomies). Those classes are not a published API: only the archive API's number and Log's version are checked at start-up, so a change in them needs a new version of this plugin, with a higher minimum Log version.

## Privacy

Exports and job caches hold your posts, private ones included, and copies of other people's posts (names, handles, words), as on the platform. They stay on your server until you delete the job. Posts that were not public become private entries. No cookies, no visitor data. Settings, Privacy has a suggested text.

## Outside services

Only during an import you started, with safe GET requests (no account's password or token is ever sent):

- Bluesky: the account's data server and Bluesky's public API (pictures of your posts, the posts you quoted or answered).
- Mastodon and Friendica: the servers of the posts you boosted or answered (ActivityPub or the Mastodon API).
- LinkedIn: public post pages, spaced out, stopped after five refusals in a row.
- Link cards: the linked pages, and the Wayback Machine (`archive.org`) for dead links, through Flaghoist Log.
- **GitHub** (`api.github.com` and its download host): update checks about twice a day, and the download when you update. No site or visitor data is sent. A release that needs a newer WordPress or PHP than the site has is not installed: WordPress refuses it where it checks, and the plugin's updater refuses the download in every other case.

## Development

The Import screen is built with `@wordpress/scripts` (`src/` into `build/`, committed: the release zip ships it as built and tested). DataViews and DataForm (`@wordpress/dataviews/wp`) are bundled: WordPress does not provide it.

```
npm install
npm run format
npm run build
npm run lint:js
npm run lint:style
```

Flaghoist Log must be cloned next to this repository (`../flaghoist-log`): PHPStan reads its classes and the tests load it first (`FLAGHOIST_LOG_DIR` points the tests elsewhere).

PHP checks (`composer install` brings the tools):

```
vendor/bin/phpcs --standard=phpcs.xml.dist
vendor/bin/phpstan analyse -c phpstan.neon.dist
bash bin/install-wp-tests.sh /tmp/wp-tests      # the newest WordPress release and its test library (WP_BUILD=nightly: the nightly); DB_NAME, DB_USER, DB_PASSWORD, DB_HOST
export WP_TESTS_DIR=/tmp/wp-tests/develop/tests/phpunit WP_TESTS_CONFIG_FILE_PATH=/tmp/wp-tests/wp-tests-config.php
vendor/bin/phpunit                              # multisite
vendor/bin/phpunit -c phpunit-single.xml.dist   # single site
```

PHPUnit runs on its own test database, never on a site's data. The Playwright tests (`tests/e2e/`) run against a WordPress site with WP-CLI and Flaghoist Log and this plugin active, WordPress in the folder the `E2E_WP_PATH` environment variable names (or where WP-CLI finds it from the current folder), with your own `playwright.config` (`baseURL` the site, logged in as an administrator) and two packages `package.json` does not list (`npm install --no-save @playwright/test @axe-core/playwright`); they put back every setting and delete what they made.

**On GitHub** (`.github/workflows/ci.yml`, every push to `main` and every pull request): php -l on PHP 8.4 and 8.5, PHPCS, PHPStan (PHP 8.4), JavaScript and style lint with a fresh build equal to the committed `build/`, PHPUnit multisite and single site on PHP 8.4 and 8.5 against the newest WordPress release and the nightly (`bin/install-wp-tests.sh`), with Flaghoist Log checked out next to this plugin (the tests load it first; `FLAGHOIST_LOG_DIR`). Playwright stays local (it needs a running WordPress site). Wait for the green tick on the commit before tagging a release: a tag `vX.Y.Z` builds `<slug>.zip` (`bin/build-zip.sh`) and publishes the release.

## Security

Please report vulnerabilities privately, never in a public issue: see [SECURITY.md](SECURITY.md).

## Contributing

Reviews, tests and issues are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md).

## License

GPL-2.0-or-later.
