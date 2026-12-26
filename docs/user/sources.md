# The sources

Each source reads one kind of export. Ask the platform for your export first: some take days to arrive.

## Bluesky

- **Get it**: Bluesky, Settings → Privacy and security → Export my data. You get a `repo.car` file.
- **Account**: on a network with the AT Protocol.
- **Imported**: your posts, replies (with the post you answered), quotes, threads, and reposts (optional), with their pictures
  and link cards. Everything is public, as on Bluesky.
- **Fetched from the web** (public, read only): your pictures from your own data server (each checked against its fingerprint),
  and the posts your replies, quotes and reposts refer to, through Bluesky's public API. A repost of a post that no longer
  exists is kept as "Reposted a deleted post".

## X / Twitter

- **Get it**: X, Settings → Your account → Download an archive of your data. Give the `.zip`, its unzipped folder, or
  `tweets.js`.
- **Account**: on a network with the protocol **Other** (nothing here posts to X). Choose the source explicitly.
- **Imported**: your posts, replies to other people and to yourself (threads), quotes and retweets, with your pictures (from the
  archive itself). `t.co` links are replaced by the real addresses.
- **Limits of the archive**: it keeps no text of other people's posts. A retweet keeps only its author and the first 140
  characters; a reply keeps the address and author of the post you answered. Videos and animated GIFs are not imported.
- **Option**: link cards for shared links (one request each, the Wayback Machine for pages that are gone): the slow part.

## Facebook (profile)

- **Get it**: Facebook, Settings & privacy → Download your information, in **JSON** format, including your posts and
  comments. Large exports are best given by their path on the server.
- **Account**: on a network with the Facebook protocol.
- **Imported**: your posts with their pictures, and your comments on other people's posts (as replies naming the person you
  answered). Events and polls become a line of text.
- **Limits of the export**: it has no post addresses (only photos have one) and does not say who could see each post. Both
  come from your **Activity log**, collected in your own browser: see [Facebook: the Activity log collector](facebook-collector.md).
  Until then, everything is imported published: review the timeline before it goes public. Likes, reactions, albums, stickers and
  videos are not imported.

## Facebook Page (Activity log file)

Facebook gives no data export for Pages. Their posts are read from the Page's Activity log with the collector; see
[Facebook: the Activity log collector](facebook-collector.md).

- **Imported**: the Page's posts and the comments it wrote, as text, with their real address, day and minute. No pictures.
- **Options**: the time zone of the browser that collected the file (used when the file does not record one); "only before" a day, to
  copy a renamed Page's old posts onto an account kept under its old name; refreshing the texts of entries already on the timeline
  from a newer collector file (an entry you edited by hand is left alone).

## LinkedIn

- **Get it**: LinkedIn, Settings → Data privacy → Get a copy of your data. Ask for the full archive, or choose "Posts" and
  "Comments". Give the `.zip` (or `Shares.csv` / `Comments.csv`).
- **Account**: on a network with the LinkedIn protocol.
- **Imported**: your posts and reshares (`Shares.csv`), your comments on other people's posts (`Comments.csv`), your reactions
  (`Reactions.csv`: Like, Celebrate, Support, Love, Insightful, Funny, Curious) and instant reposts (`InstantReposts.csv`).
  Posts visible to anyone are public; others are imported private. Reactions are public entries of the kind "reaction": hide
  them from the main feed in Flaghoist → Log settings → Timeline if you prefer.
- **Read from LinkedIn's public pages** (no login, requests spaced out): your posts' pictures, the posts you quoted, answered or
  reposted (a copy of each), and the real addresses behind `lnkd.in` links. If LinkedIn refuses several requests in a row, the
  rest is imported from the export alone; run the same import again later to fill in what is missing.
- LinkedIn's export keeps about four years of posts. The "quick" export (only what you uploaded) has no list of posts: ask for
  the complete one.

## Mastodon (and other ActivityPub archives)

- **Get it**: Mastodon, Preferences → Import and export → Request your archive. Give the `.zip`, its folder, or `outbox.json`.
  Other servers that write the same archive (Pixelfed may) are read the same way.
- **Account**: on a Fediverse network, with the handle the archive belongs to (`profile-name@server.example`); another account
  is refused.
- **Imported**: posts, replies (your own threads too), quotes and boosts, with the pictures from the archive. Public and
  unlisted posts are public; **followers-only posts become private**; **direct messages are left out** (an option imports them
  as private entries).
- **Fetched from the web**: the posts your boosts, replies and quotes refer to, from their own servers (public, read only). A post
  that is gone is kept as "Reposted a deleted post" (a boost) or with its address only.

## Friendica

- **Get it**: Friendica, Settings → Export personal data → "Export all". You get a `.backup` file, usually large: give it by its
  path on the server, and choose the source explicitly.
- **Account**: on a Fediverse network, with its handle filled in; the backup must come from that account's server.
- **Imported**: your posts, comments and boosts. The posts you boosted or answered come from the backup itself. Private posts
  stay private; likes and deleted posts are left out. Pictures are copied from their addresses on your server.
- **Privacy**: the backup's first line holds your account's settings, including your password hash and e-mail address. The
  importer never reads that line beyond the server's address and version. Delete the backup once the import is done.

## Not supported yet

Instagram / Threads, Reddit, YouTube, PeerTube, Pixelfed's own format, Misskey, Lemmy, Medium, Substack, Ghost, Blogger, Flickr,
Pinterest, Meetup, Eventbrite: each needs a real sample export before a source can be written. Developers can add their own
source: see [Adding a source](../developer/adding-a-source.md).
