# Contributing to Flaghoist Log Import

Thank you for looking. Flaghoist Log Import is young, written with AI help, and I maintain it mostly alone: reviews from human developers are the most useful contribution right now. It builds on Flaghoist Log.

## Ways to help

- **Review the code**: security, performance, accessibility, WordPress best practices, multisite edge cases. Open an issue describing what you found, with file and line.
- **Test on your setup**, especially what I do not test daily: large exports (years of posts), archives from servers other than Mastodon (Akkoma, GoToSocial, Friendica), X archives of different years, Facebook and LinkedIn exports in other languages, hosts with short time limits, Nginx and OpenLiteSpeed.
- **Report bugs**: what you did, what you expected, what happened, WordPress and PHP versions, other active plugins, and anything in `debug.log`. For an import: the source, roughly how large the export is, and the job's report. Never attach the export itself: it holds private data.
- **Suggest features**: open an issue first. Flaghoist Log Import builds on what WordPress core already has, so the first question is often "can core already do this?".

**Security issues are never reported in public issues.** See [SECURITY.md](SECURITY.md).

## Before a pull request

Please open an issue first, so we can agree on the approach. Then:

- Target WordPress 7.2+ and PHP 8.4+.
- Never modify WordPress core or third-party plugins: hooks, filters and public APIs only.
- Follow the naming conventions (prefix `flaghoist_log_import`, `Flaghoist\Log_Import` namespace, `flaghoist-log-import` text domain).
- All user-facing strings translatable, US English, `sprintf` with numbered placeholders and `/* translators: */` comments.
- No telemetry; every outside request is listed in the README (Outside services), and a new one needs the site owner's action or opt-in; no new database table without agreeing on it first.
- Check capabilities on the site where the action happens; nonces; sanitize input, escape output.

## Checks

Every pull request must pass the repository's CI (`.github/workflows/ci.yml`). [README.md](README.md) says what it runs and how to run the same checks locally.

## AI-assisted contributions

My own work is written with Claude Code and says so in each commit (`Co-Authored-By`). If you use AI tools, please say so in your pull request too. Either way, you are responsible for having read, run and understood what you submit.

## License

By contributing, you agree that your contribution is licensed under GPL-2.0-or-later, like the rest of the project.
