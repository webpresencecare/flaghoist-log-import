# Flaghoist Log Import: documentation

Flaghoist Log Import brings the posts you already made on social networks onto your **Flaghoist Log** timeline (which it requires), from the export files the platforms give you. It reads, it never posts.

## For site owners

1. [Getting started](user/getting-started.md): how an import works, step by step.
2. [The sources](user/sources.md): how to get each export, what is imported and what is not.
3. [Facebook: the Activity log collector](user/facebook-collector.md): addresses, audiences, and Facebook Pages.
4. [Command line](user/command-line.md): `wp flaghoist-log-import` for large exports.

## For developers

1. [Architecture](developer/architecture.md): sources, runners, jobs, outgoing requests.
2. [Adding a source](developer/adding-a-source.md): the `flaghoist_log_import_sources` filter and the runner contract.
3. [Hooks reference](developer/hooks.md).
