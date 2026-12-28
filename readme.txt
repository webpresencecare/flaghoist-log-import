=== Flaghoist Log Import - Social Media Exports ===
Contributors: patricia70
Tags: import, social media, mastodon, bluesky, facebook
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.4
Requires Plugins: flaghoist-log
Stable tag: 0.1.14
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Brings the posts you already made on social networks onto your Flaghoist Log timeline, from the export files the platforms give you.

== Description ==

Platforms let you download your data. Flaghoist Log Import turns those downloads into entries on your Flaghoist Log timeline: years of posts, replies, quotes, reposts and reactions, with their pictures, link cards, threads and dates, on your own site. It reads; it never posts anything anywhere.

* **Sources**: Bluesky, X / Twitter, Facebook (profile export, and Pages through their Activity log), LinkedIn, Mastodon (and servers writing the same archive) and Friendica.
* **A dry run first**: what the file holds, what is already on the timeline, what would be downloaded, what would be private. Nothing is written before you start.
* **Resumable**, with a progress bar; rate limits are waited out.
* **Never twice**: posts already on the timeline are recognised, however they got there.
* **Private stays private**: posts that were not public become private entries.
* **Command line** for large exports.

Needs Flaghoist Log 0.2.3 or later, active on the same site.

Security: please report vulnerabilities privately through GitHub: https://github.com/webpresencecare/flaghoist-log-import/security/advisories/new . Never in a public support thread.

== Privacy ==

An import keeps its files (your export, and copies of the posts you answered with their authors' names) on your server until you delete it from the Import screen; the screen reminds you. Posts that were not public become private entries. The plugin sets no cookies and keeps no visitor data.

== External services ==

* During an import you started: the servers of the posts you answered, quoted or boosted (Bluesky's public API and your data server, Mastodon or Friendica servers, LinkedIn's public post pages), to copy those posts and your pictures; linked pages and the Wayback Machine (https://archive.org, terms https://archive.org/about/terms.php) for link cards. Sent: the addresses only; never a password or token.
* Updates: about twice a day the GitHub API (api.github.com), and GitHub's download host when you update. Sent: the repository's name and the plugin's name as User-Agent. GitHub terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service, privacy: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

== Uninstall ==

Deleting the plugin deletes its import files on every site. The imported entries stay on the timeline: they are Flaghoist Log's.

== Changelog ==

= 0.1.14 =
* Ready for PHP 8.6: an internal constant has a new name, because PHP 8.6 reports the old one as deprecated. No change in behavior.

= 0.1.13 =
* Translations: texts that were one entry with two meanings are now separate entries for translators, and every hint for translators describes its own text. No change in behavior.

= 0.1.12 =
* French translation (fr_FR): every text of the plugin, in the release zip. No change in behavior.

= 0.1.11 =
* WP-CLI, facebook-links: without --timezone the command now reads the rows in the time zone the collector files record (it used the site's), so on a site in another time zone than the browser's more posts are matched, and fewer entries that were not public stay unmatched. It says which time zone it used; when the files record none or different ones it uses the site's and says so.

= 0.1.10 =
* Facebook link collector (tools/facebook-link-collector.js): a row's text is no longer cut at 20,000 characters, so a very long Page post keeps its end.
* Docs: the facebook-links command uses the site's time zone unless you give --timezone (the docs said it read the zone saved in the files).
* Clearer words: the message about a path that cannot be read names the folder exactly (the folder that holds WordPress's folder, or the uploads folder), and the Facebook Page options say what a collector file holds (a time zone, full texts) instead of speaking of older collector files.
* The release zip now holds a translations template (languages/flaghoist-log-import.pot) and build/third-party-notices.txt: the npm packages inside the built scripts, each with its version and license.
* Docs: the collector's page describes its files by what they hold; the developer docs explain the two names in the code that differ from the screens' (wall for the timeline, workspace for a project); the readme says what the browser tests need.

= 0.1.9 =
* Facebook: a photo post gets its address whatever its album is called (before, only in the albums Facebook names itself).
* Comments, docs and test data tidied.

= 0.1.8 =
* Plugins screen: the automatic updates switch stays in sight while a release the site cannot run is on offer. With 0.1.7 the screen said that automatic updates were disabled; no such release is installed either way.
* Code: the browser tests read WordPress's folder from their settings.

= 0.1.7 =
* A release that needs a newer WordPress or PHP than the site has is not installed: WordPress refuses it where it checks, and the plugin's updater refuses the download in every other case.
* Built with the newest WordPress packages. The lists follow their newer look (neutral colors for selected rows, clearer focus rings).

= 0.1.6 =
* Needs Flaghoist Log 0.2.3 or later (was 0.2.0): earlier versions do not keep the pictures of private log posts away from visitors. Update Flaghoist Log first if it is older.
* Docs: how the plugin builds on Flaghoist Log; the web server rules that protect an import's files are explained in one place (Getting started, Server configuration); how to report a security problem and how to contribute.

= 0.1.5 =
* Code: translations load through WordPress's own loading (the plugin's Domain Path, WordPress 6.8 and later); the plugin no longer calls load_plugin_textdomain(). Nothing changes on sites.

= 0.1.4 =
* Docs: the `.htaccess` the importer writes in its folder works on Apache only (nginx ignores it, OpenLiteSpeed reads only rewrite rules from it): the folder's unguessable name is what protects the files. Getting started now gives the rules that block the folder on Apache, nginx and OpenLiteSpeed, including the folders of a network's other sites.
* With Flaghoist Log 0.2.3 or later, imported pictures are attached to their post and follow its visibility: the pictures of followers-only, direct, protected or non-public posts are no longer listed to visitors by the REST API.

= 0.1.3 =
* Facebook export: a picture that is there but cannot be read now gets the note "A picture of this post is not in the export" instead of "It is not a picture this site can keep".
* Code: one check fewer when reading a file of a Facebook export.

= 0.1.2 =
* Export files read in one piece, job files, temporary pictures and the WP-CLI report go through WordPress's Filesystem API (large archives are still read piece by piece, which the API cannot do). The WP-CLI report now stops with an error when it cannot be written.
* Code: the generated script files (`*.asset.php`) stop when opened directly.

= 0.1.1 =
* In the Flaghoist menu (shared with Flaghoist Log and Flaghoist Outbound); needs Flaghoist Log 0.2.0 or later.
* Requests name the plugin and its version only, never the site's address.

= 0.1.0 =
* First version: six sources (Bluesky, X, Facebook, LinkedIn, Mastodon, Friendica) onto Flaghoist Log's wall; the Import screen on DataViews and DataForm; files kept until an import is deleted, with a warning; WP-CLI for large exports.
