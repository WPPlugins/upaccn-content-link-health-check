=== ModelGain Content Link Health Check – Broken Link Checker ===
Contributors: upaccn
Tags: broken links, link checker, broken link checker, 404, redirects
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find broken links, redirects to dead pages and missing images in your content, see which post uses each one, without false alarms.

== Description ==

Broken links frustrate readers, waste crawl budget and make a site look abandoned. Most broken link checkers either need a cloud account or flood you with "broken" results that are really rate limits, logins or bot protection.

ModelGain Content Link Health Check is a lightweight broken link checker that runs on your own WordPress site. It scans links and images in published posts, pages and other public post types, checks each unique URL in small batches, and shows **which post uses which link**, so fixing takes minutes.

= Fewer false positives =

* **Broken** is reserved for hard not-found responses: HTTP 404 and 410, including a link that redirects to a missing page.
* **Redirect** means the link still reaches a working page through one or more redirects. The final destination is shown, so you can link to it directly.
* **Retry** is used for 401/403, 429 rate limits, 5xx server errors and DNS/TLS/network failures, which are often temporary or caused by bot protection.
* **OK** means the URL responded successfully during the scan.
* **Ignored** is for links you have checked by hand. They stay out of Needs attention in every later scan until you stop ignoring them.

Servers that answer a HEAD request with 404 or 405 get a small GET request before anything is labelled Broken, so a working page is not reported as missing. If that GET fails, for example with a timeout, the link is retried later instead of being labelled Broken.

One blocked or rate-limited request is never presented as proof that a page disappeared.

= Built for real sites =

* **No account, no cloud crawler.** Discovery, deduplication and classification run on your server.
* **Gentle on hosting.** Short browser-driven batches instead of one long PHP request. Each URL is checked once even if it appears in many posts.
* **Resume scan.** Close the tab mid-scan and continue where it stopped.
* **Every problem is reachable.** Results open on **Needs attention** (Broken, Redirect, Retry and Unknown), with status filters and pagination for large sites.
* **Source evidence.** Each URL lists the posts that contain it, with edit links.
* **Follows redirect chains** up to five hops, catches redirect loops, and checks every hop against private network addresses.
* **Missing images.** Image sources (`<img src>`) in your content are checked too.
* **Recheck one link** after you fix it, without rescanning the whole site.
* **Ignore** a link you know is fine, such as a page behind a login, and it stays ignored after fresh scans.
* **Shareable remediation summary.** Preview, copy (plain text/Markdown), or download a standalone client-side PDF with neutral fixed metadata (counts, HTTP codes, and fixed action labels only—no site identity, admin URL, paths, post titles, or diagnostic logs by default). Admin-only opaque item references (`Link #ID` / `Post #ID`), public external domains, and the optional WordPress.org attribution footer are all off unless explicitly checked.
* **Read-only.** It never edits posts, unlinks URLs or creates redirects behind your back.
* **Clean uninstall.** Scan data lives in two small local tables that are removed on uninstall.

The plugin scans links (`href`) and images (`src`) stored in WordPress content. It does not crawl rendered page-builder output or check script and style assets.

= Pro add-on: get told when links break =

The free plugin is complete for manual scans and stays free, with no locked features or license prompts. If you would rather not remember to scan, the optional [Pro add-on](https://modelgain.com/products/content-link-health-check/?utm_source=wordpress.org&utm_medium=readme&utm_campaign=clhc-pro) adds:

* Scheduled daily or weekly background scans.
* One email per scheduled scan, only when links break that were fine in the previous scan (optionally new redirects too), naming the posts to edit.
* Posts to fix: every post with broken links, most broken first, with edit links and a one-row-per-post CSV.
* Scan history (last 20 scans): newly broken links, new redirects and links that were fixed.
* CSV export of the latest results with post title, view URL and edit URL.
* WP-CLI: `wp modelgain-clhc scan --fail-on=new-broken`, `history` and `export --by=post`.

Pro is $19.99 per year or $29.99 once for lifetime use, per site, sold through Freemius.

== External services ==

ModelGain Content Link Health Check sends HTTP requests only when an administrator starts a scan or manually rechecks a URL. The destination URLs come from links already stored in published WordPress content. Password-protected posts are skipped: their links and images are never requested, stored or exported, and links an earlier version stored for password-protected, private or unpublished posts are removed on update. When a post gets a password, is made private or stops being published, its stored links are removed at once, any ignored URL that appears only in that post (in its earlier or its new content) is removed from the ignore list, and each full scan forgets ignored URLs that are no longer in published content.

For each discovered HTTP/HTTPS link or image, the plugin first sends a HEAD request. If the destination answers HEAD with HTTP 403, 404, 405, 410 or 501, the plugin may send a bounded GET request with a Range header to confirm the result. When the destination redirects, the plugin requests each redirect target the same way, up to five redirects per link. Ignored links are not requested. The request uses a User-Agent containing the plugin version and this site's public home URL. As with ordinary server-to-server HTTP traffic, the destination can observe the originating server IP address.

The plugin does not send WordPress account credentials, cookies, post contents, customer data, or a central telemetry payload. Because destinations come from links in the site's own published content, they may belong to many unrelated third-party websites; there is no single external service operator or universal terms/privacy URL for those destinations.

== Installation ==

1. Install the plugin from **Plugins → Add New** by searching for "ModelGain Content Link Health Check", or upload the ZIP.
2. Activate it.
3. Open **Tools → Content Link Health**.
4. Click **Start fresh scan** and keep the browser page open while the incremental scan runs. If you close it, use **Resume scan**.

== Frequently Asked Questions ==

= How do I find broken links in WordPress? =

Install this plugin, open **Tools → Content Link Health** and click **Start fresh scan**. When it finishes, the **Needs attention** view lists broken links, redirects and links to retry, each with the posts that contain it.

= Does this plugin edit or unlink broken URLs? =

No. The plugin is read-only. It gives you source-page evidence so you can decide what to change.

= Why is a 403 or 429 response not marked Broken? =

Because those codes can be caused by authentication, anti-bot rules, rate limiting, or other request-specific conditions. The plugin labels them **Retry** so a transient or automated-client restriction is not presented as proof that the URL is gone.

= Will it slow down my site? =

Checks only run while an administrator has the scan screen open, in short batches. Nothing runs on the front end and there is no background crawler in the free plugin.

= Does this plugin need a cloud account? =

No. Discovery, deduplication, status classification, and scan storage run on your WordPress site.

= Does it follow redirects? =

Yes, up to five redirects, one at a time. If the chain ends on a working page the link is listed as a Redirect with its final destination. If it ends on a missing page it is listed as Broken, because that is what visitors see. Redirect loops and very long chains are listed as Unknown.

= Does it check images? =

Yes. Images inserted in post content (`<img src>`) are checked like links. Images that a theme or page builder adds when the page is rendered are not scanned.

= How do I stop a link from showing up every time? =

Click **Ignore** next to it. Ignored links are not requested again and do not appear under Needs attention, including after a fresh scan. Open the **Ignored** filter and click **Stop ignoring** to check one again.

= Can I share a remediation summary with an editor or client? =

Yes. After a scan finishes, open **Shareable remediation summary** (or click **Share handoff**). By default, the live preview, copied plain text/Markdown, and downloaded standalone PDF use a strictly closed schema with neutral fixed PDF metadata: fixed status/action labels, UTC scan time, coverage counts, and HTTP status-code aggregates only—no site name or host, no `wp-admin` page URL, no URLs or paths, no query strings, no post titles or permalinks, and no raw diagnostic text. If you are sharing with a teammate who has WordPress admin access, you can explicitly opt in per export to an opaque item checklist (`Link #ID` and public `Post #ID` references, up to 50 rows) and optionally public external destination hostnames (never your own site, private/IP hosts, paths, queries, or raw logs). The tool attribution footer is independent and off by default. For bulk CSV exports across the whole site or scheduled email alerts, see the optional Pro add-on.

= Is there a Pro version? =

Yes. The free plugin is complete for manual scans and will stay free. The separate Pro add-on adds scheduled scans, scan history and comparison, an email naming the posts when new broken links appear, a list of posts to fix, CSV export and WP-CLI commands. The small Pro card on the scan screen can be hidden with one click, and the free plugin never asks for a license.

== Screenshots ==

1. Scan summary and the Needs attention view: broken links, redirects and links to retry.
2. Each URL with its HTTP evidence, final destination and the posts that use it.
3. Ignored links stay out of Needs attention until you stop ignoring them.

== Upgrade Notice ==

= 2.1.0 =
Adds a local, closed-schema Shareable remediation summary (copy plain text/Markdown or download standalone client-side PDF with neutral metadata) with explicit opt-in opaque item details. No new external requests or settings; existing scan data and Pro compatibility are unchanged.

= 2.0.0 =
Follows redirects to the final page, so a redirect to a missing page is now reported as Broken. Also checks images and lets you ignore links. Run a fresh scan after updating.

== Changelog ==

= 2.1.0 =
* New: Shareable remediation summary—preview, copy as plain text/Markdown, or download a standalone client-side PDF with neutral fixed metadata, coverage counts, and HTTP status-code aggregates.
* Privacy: default exports contain only allowlisted fixed labels, UTC timestamps, numeric counts, and HTTP codes—never site name/host, browser page title/admin URL, target URLs, paths, queries, post titles/permalinks, private/password-protected posts, or raw diagnostic logs.
* Opt-in admin detail: explicit per-export toggles with clear privacy notices add opaque local item references (`Link #ID` and public `Post #ID`, up to 50 rows) and optionally public external destination hostnames only (still excluding own/private/IP hosts, paths, queries, credentials, titles, and raw logs).
* Compliance: 100% local generation with zero outbound requests or telemetry; optional WordPress.org attribution footer is independent and off by default.
* Compatibility: preserves all existing tables, options, add-on hooks, local admin diagnostic workflow, and Pro CSV/scheduled features.

= 2.0.0 =
* New: redirects are followed up to five hops. A link that redirects to a missing page is now Broken instead of a harmless Redirect, and loops are flagged.
* New: image sources in post content are checked, so missing images show up with the post that uses them.
* New: Ignore a link you have checked by hand. It stays ignored after fresh scans until you stop ignoring it or the link is no longer in published content.
* Privacy: password-protected posts are no longer scanned. Links stored for them by earlier versions are removed on update, and a post's stored links, and ignored URLs found only in that post, are removed as soon as it gets a password, is made private or stops being published.
* Improved: a server that answers HEAD with 404 gets a small GET request first, so working pages on servers without HEAD support are no longer reported as broken.
* Improved: a one-line summary after each scan that counts only checked links as working, when the last scan finished, clearer empty states and translatable progress messages.
* Compatibility: tested with WordPress 7.2 (PHP 8.3) and 6.9 (minimum). Existing results and settings are kept. The new linkprobe_ignored_urls option is removed on uninstall.

= 1.0.2 =
* Added canonical Plugin URI and Author URI headers so WordPress.org displays the product homepage link.

= 1.0.1 =
* Clearer plugin name, description and FAQ for people searching for a broken link checker.
* A small, dismissible card on the scan screen describes the optional Pro add-on. It is hidden when Pro is active. No feature of the free plugin changed or became limited.
* Uninstall also removes the per-user "hide Pro card" preference.


= 1.0.0 =
* Added status filters (Needs attention, Broken, Redirects, Retry first, Unknown, OK, All) and pagination, so every result is reachable on large sites instead of only the first 100.
* Added Resume scan to continue an interrupted scan without starting over.
* Added stable add-on hooks: `linkprobe_loaded` and `linkprobe_scan_completed`.
* No change to stored data, settings or the plugin slug.

= 0.1.1 =
* Unified the public plugin name and publisher branding under ModelGain. No change to plugin slug, settings, stored data, or behavior.

= 0.1.0 =
* Added local link discovery for published public post types.
* Added low-resource incremental URL checking.
* Added conservative Broken, Redirect, Retry, Unknown, and OK classifications.
* Added source-post evidence and individual URL rechecks.
* Added clean uninstall of local diagnostic data.

