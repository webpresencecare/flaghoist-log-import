# Security

## Reporting a vulnerability

Please report a security problem privately: on GitHub, this repository's **Security** tab, **Report a vulnerability** (https://github.com/webpresencecare/flaghoist-log-import/security/advisories/new), not in a public issue. I reply as soon as I can and publish a fix before the problem is made public.

Soon, Flaghoist Log Import will also take part in Patchstack's vulnerability disclosure program; this page will then link it.

## What happens next

1. I confirm that I received your report, and we discuss it in the private advisory.
2. I fix a valid report within 30 days and tell you when the fixed version is released.
3. I publish the advisory after the fix is released, with a CVE where it applies, and credit you if you wish.

## Supported versions

Only the latest release receives security fixes. Releases are published in this repository's GitHub releases, and the plugin's own updater (`includes/class-updater.php`) offers the latest one on the site's Plugins and Updates screens.

## Scope

In scope: the code in this repository, as released. Out of scope: WordPress core, Flaghoist Log (it has its own repository: report there), other plugins and themes, and the platforms whose export files are read (report to their maintainers), and issues that need an administrator account to exploit against their own site, unless they cross a site boundary they should not.

## Release checklist

Before tagging a release, go through every point for the code that changed since the last release. Tick it, or write "not relevant" next to it. Every REST route has a permission callback; the REST tests (`tests/phpunit/RestTest.php`) call them as a visitor and as users without the needed capability.

### Access control

1. [ ] **Who the user is** comes only from WordPress (`get_current_user_id()`), never from a cookie, header or parameter of the request (no `X-Forwarded-For`, no "previous user" cookie).
2. [ ] **No route without a real check**: every REST route has a permission callback that checks a capability; a public one has its reason and shows nothing private; no `wp_ajax_nopriv_`; a nonce is never the only check.
3. [ ] **Post types and IDs from the request** (`post_type`, `include`, `post_id`, `blog_id`) are checked: the type is one the route serves, the post is readable by this user.
4. [ ] **Drafts, private and future posts** never listed or counted for people who may not read them (`'perm' => 'readable'`, or a capability check per post).
5. [ ] **Password-protected posts**: no content, excerpt or rendered blocks without `post_password_required()`.
6. [ ] **No shared cache across users**: nothing cached while a privileged user is logged in and served to visitors; pages with a visitor's own data are not cached (`nocache_headers()`, and the cache plugin's own call).
7. [ ] **Network actions** (plugins, themes, users, network options, other sites) need network capabilities, not `manage_options`; `switch_to_blog()` only to a site where the user has the rights.
8. [ ] **Roles and capabilities** never changed from a request (no `add_user_to_blog()`, `add_cap()` or user meta written for the asking user without a check).

### Files and requests

9. [ ] **No PHP file does work when called directly**: every file starts with the `ABSPATH` guard; none loads `wp-load.php`.
10. [ ] **No protection by `.htaccess`** (many servers ignore it): an import's files only in its folder with a random name, deleted with the job; the server rules in the user docs stay correct.
11. [ ] **Requests to other servers** only through `Http` (`wp_safe_remote_get()`, GET only, a size cap), only during an import the owner started, or for updates; the answer is never sent back as it came.
12. [ ] **TLS checks on**: no `sslverify => false`, no `CURLOPT_SSL_VERIFYPEER` off.
13. [ ] **Secrets**: none stored by this plugin, and no account's connection details sent with its requests; never a token or password in JavaScript, REST answers, logs or URLs.
14. [ ] **Redirects** with `wp_safe_redirect()`.
15. [ ] **Output escaped**: block attributes, meta, remote content through `esc_*()` or `wp_kses*()`.

### Loading and performance

16. [ ] **Nothing too early**: no `current_user_can()`, `wp_get_current_user()` or `is_user_logged_in()` in filters that can run before `plugins_loaded`; translations from `init`.
17. [ ] **No work on every request**: no writes, remote calls or upgrades while plugins load; no sessions or cookies for visitors; assets only where they are used.
18. [ ] **No unbounded growth**: logs and tables have a retention; large options are not autoloaded.
19. [ ] **Cron**: the `cron_schedules` filter adds to the list, never replaces it; jobs run on every site that needs them.
20. [ ] **No `wp_cache_flush()`** (it empties the whole network's cache): delete the plugin's own keys.

### PHP and standards

21. [ ] **PHP 8.4, 8.5 and 8.6 clean**: no implicitly nullable parameters (`Type $x = null`), no dynamic properties, nothing deprecated.
22. [ ] **No call home**: no telemetry; every outside request is listed in the README (Outside services), with what starts it and what is sent.
23. [ ] **Personal data**: exports and job caches stay only until the job is deleted, and everything goes on uninstall; posts that were not public become private entries; the suggested privacy policy text (Settings, Privacy) says what is kept.

### Checks on the release build

- [ ] Every PHPUnit test passes, multisite and single site (`vendor/bin/phpunit`, `vendor/bin/phpunit -c phpunit-single.xml.dist`).
- [ ] **Plugin Check** on the unpacked release zip (`bin/build-zip.sh`, then `wp plugin check flaghoist-log-import` with the Plugin Check plugin): no error; each warning fixed or explained.
- [ ] **Attack surface** of the unpacked release zip: every new route, superglobal, remote request, file write and SQL query is one you expected.
