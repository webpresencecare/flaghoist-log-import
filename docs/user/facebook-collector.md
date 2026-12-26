# Facebook: the Activity log collector

Facebook's data export leaves out three things the timeline needs: the **address** of each post and comment, **who could
see it** (the audience), and anything posted by a **Page** (Pages have no export at all). All three are visible in
Facebook's Activity log. `tools/facebook-link-collector.js` reads them from that page **in your own browser, while you
are logged in**: it only reads the page, clicks nothing, sends nothing anywhere, and downloads a `.json` file at the end.
Flaghoist Log Import then uses that file.


## 1. Collect

1. On Facebook: menu, Settings & privacy, **Activity log** (`facebook.com/allactivity`). In the left column choose
   **Your Facebook activity, Posts** (for comments: **Comments and reactions, Comments**). Close the notifications panel.
   For a **Page**: switch to the Page first (your profile menu, then the Page), then open the Page's own Activity log.
2. **One year at a time:** at the top of the list, **Filters, Date**: choose a start and an end date (for example
   1 January to 31 December 2021) and apply. The Date filter takes one year at most.
3. Open the browser console (F12, Console; in Firefox type `allow pasting` and press Enter the first time), paste the
   whole content of `facebook-link-collector.js` and press Enter. A box appears at the bottom right saying `ready`.
4. `flaghoistCollect.probe()` shows how many rows the collector sees.
5. `flaghoistCollect.start()`: the page scrolls by itself and the box shows how many rows it has and how far back it got.
   It stops by itself after 90 seconds with nothing new (or type `flaghoistCollect.stop()`) and downloads
   `facebook-links.json`. If it stopped too early, run `flaghoistCollect.start()` again: it keeps what it already has.
6. Rename each download so you can tell them apart (for example `fb-posts-2021.json`, `fb-comments-2021.json`,
   `facebook-links-posts-mypage.json`) and keep them all. They hold your posts' words and addresses: keep them private.

**Check it got everything:** when `start()` has finished, without leaving or reloading the page, type
`flaghoistCollect.audit( "Jane Doe" )` with your name as the rows show it. It counts the rows the page shows per month
and compares them with what was collected; a month marked `<-- not collected` needs another look.

## 2. Use the files

The commands below take files inside the folder that holds WordPress's folder (one level above WordPress) or inside the
uploads folder.

### Your profile: fill in addresses and audiences

The profile's posts and comments come from the regular data export (import them first, source "Facebook"). The
collector files then add what the export lacks:

```
wp flaghoist-log-import facebook-links /path/to/fb-posts-2021.json [more files…] --account=<your profile's account id> --report=/path/to/report.json
wp flaghoist-log-import facebook-links /path/to/fb-comments-2021.json --account=<your profile's account id> --comments
```

Read the numbers and the report, then run the same command again with `--apply`. Only EMPTY addresses are filled, an
ambiguous match is never written, and an entry whose audience was not plain "Public" becomes private (Friends, Friends
of friends, Custom, Only me, and any group, even a public one). The files record the browser's time zone
(`timezone`), and the command uses it; when a file records none, or the files record different ones, it uses the
site's and says so: then add `--timezone=Europe/Paris` (the browser's zone), or give the files of one zone at a time.
The report says whether the times were used.

| Option | What it does |
|---|---|
| `--account=<id>` | The account the files belong to: only its entries that a Facebook import made are matched or changed (not a Page's entries on another account, not entries logged by hand). |
| `--apply` | Write. Without it, nothing is changed (a dry run). |
| `--comments` | Fill the comments (log posts of kind reply) from files collected on the Comments page, instead of the posts. |
| `--no-privacy` | Do not make entries private. |
| `--unseen-private` | Also make private every published Facebook entry of that kind that appears in none of the files given (nothing says it was public). Use it only once ALL the files of that kind are given. Only the account's own imported entries are touched. |
| `--timezone=<zone>` | The time zone the browser showed the times in, trusted as given. Without it: the zone the files record, or the site's when they record none or different ones. |
| `--report=<file>` | Also write the full lists (matched, ambiguous, unmatched) as JSON. |

An entry you made public in the audience review (Flaghoist, All log posts: the Audience filter and "Make public") is
never made private again by this command.

### A Page: import its posts

A Page has no export, so the collected rows ARE its posts. Collect the Page's **Posts** and its **Comments** in the same
session (a comment finds the post it belongs to by the post's address, and Facebook can change addresses between
sessions). Then import each file onto the Page's account, in **Flaghoist, Import** (source "Facebook Page (Activity
log file)") or on the command line:

```
wp flaghoist-log-import run /path/to/facebook-links-posts-mypage.json --account=<the Page's account id> --source=facebook_activity --dry-run
```

Likes and reactions, profile-picture and cover changes and albums are left out. A comment the Page wrote under its own
post continues that post as a thread; other comments become replies. A comment whose row shows an audience other than
Public, or none, is imported private. The Activity log shows a post's text without its own line breaks, so Page entries
have no paragraphs.

| Option | What it does |
|---|---|
| `--timezone=<zone>` | The time zone of the browser that ran the collector, when the file does not record it. Default: the site's. |
| `--before=<YYYY-MM-DD>` | Only rows of days before this one, for example to copy a renamed Page's old posts onto its old account. |
| `--page=<name>` | The Page's name as the rows write it, when it cannot be read from them. |
| `--update-text` | Entries already on the timeline get this file's text when it has the same words (see below). |

**Refreshing texts:** a file whose rows have no `lines` (the whole row) holds long texts cut at 1500 characters. Collect
again with this collector and import the new file with `--update-text` (on the Import screen: the option in the Page
settings): entries already on the timeline get their full text; an entry you edited by hand is left alone and listed.

**Changed addresses:** Facebook does not keep a post's address stable between sessions. A row whose address is new is
compared with the account's entries at the same minute, posts with posts and comments with comments: the one with the
same words (or the only one at that minute) is taken as already there, so a second import does not copy it twice.

## How it reads the page (for maintainers)

Rows are grouped by day under one date header; each row has a "View" link, which is the address of that very post or
comment (a reply's address has `comment_id` and `reply_comment_id`; the word "comment" inside the sentence links to the
parent comment instead). The time at the end of a row is the post's time to the minute, in the browser's time zone.
Comments in private groups are not in Facebook's export, so they never match. Rows are read with Facebook's English
wording: set Facebook's language to English before collecting.
