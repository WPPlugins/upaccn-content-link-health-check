=== ModelGain Content Link Health Check ===
Tags: broken links, link checker, 404, redirects, site maintenance
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Scan WordPress content for broken and redirected links locally, with clear source pages and retry-aware diagnostics.

== Description ==

ModelGain Content Link Health Check is a focused broken-link diagnostic tool for WordPress content. It scans published posts, pages, and other public post types locally, checks each discovered HTTP or HTTPS link in small batches, and shows exactly which WordPress content contains each URL.

The first release deliberately stops at diagnosis. It does not edit posts, create redirects, calculate an SEO score, connect to a cloud crawler, or require an account.

Its key difference is conservative status handling:

* **Broken** is reserved for hard not-found responses such as HTTP 404 and 410.
* **Redirect** highlights 3xx responses so you can decide whether to update the source URL.
* **Retry** is used for authentication failures, rate limits, server errors, DNS/TLS/network failures, and other evidence that may be temporary or caused by bot protection.
* **OK** means the URL responded successfully during the scan.

This reduces the common failure mode where one blocked or rate-limited request is presented as if a page definitely disappeared.

The plugin uses short browser-driven batches instead of one long PHP request. It deduplicates URLs, keeps a list of source posts for each URL, and lets administrators manually recheck individual results. If the browser tab is closed mid-scan, **Resume scan** continues where it stopped.

Results open on **Needs attention** (Broken, Redirect, Retry and Unknown) and can be filtered by status and paged through, so large sites see every problem link, not only the first screen.

The plugin scans anchor (`href`) links in stored WordPress content. It does not yet crawl rendered page-builder DOM output or validate image/script/style assets.

No telemetry is sent. The only external requests are the URL checks you explicitly start. Scan data is stored in small local diagnostic tables and removed when the plugin is uninstalled.

== External services ==

ModelGain Content Link Health Check sends HTTP requests only when an administrator starts a scan or manually rechecks a URL. The destination URLs come from links already stored in published WordPress content.

For each discovered HTTP/HTTPS link, the plugin first sends a HEAD request. If the destination rejects HEAD with HTTP 403 or 405, the plugin may send a bounded GET request with a Range header to obtain enough response information for diagnostics. The request uses a User-Agent containing the plugin version and this site's public home URL. As with ordinary server-to-server HTTP traffic, the destination can observe the originating server IP address.

The plugin does not send WordPress account credentials, cookies, post contents, customer data, or a central telemetry payload. Because destinations come from links in the site's own published content, they may belong to many unrelated third-party websites; there is no single external service operator or universal terms/privacy URL for those destinations.

== Installation ==

1. Upload the plugin or install it from WordPress.org when available.
2. Activate ModelGain Content Link Health Check from the Plugins screen.
3. Open **Tools → Content Link Health**.
4. Click **Start fresh scan** and keep the browser page open while the incremental scan runs.

== Frequently Asked Questions ==

= Does this plugin edit or unlink broken URLs? =

No. The plugin is read-only. It gives you source-page evidence so you can decide what to change.

= Why is a 403 or 429 response not marked Broken? =

Because those codes can be caused by authentication, anti-bot rules, rate limiting, or other request-specific conditions. The plugin labels them **Retry** so a transient or automated-client restriction is not presented as proof that the URL is gone.

= Does this plugin need a cloud account? =

No. Discovery, deduplication, status classification, and scan storage run on your WordPress site.

= Does it follow redirects? =

The first request does not automatically follow redirects because the redirect itself is useful maintenance evidence. The plugin records the redirect response and target when the server provides one.

= Does it scan images and page-builder rendered output? =

Not currently. The plugin scans anchor links stored in WordPress post content.

= Is there a Pro version? =

Yes. The free plugin is complete for manual scans and will stay free. The separate ModelGain Content Link Health Check Pro add-on adds unattended scheduled scans, scan history and comparison, an email when new broken links appear, CSV export and WP-CLI commands. See https://modelgain.com/products/content-link-health-check/ for details. The free plugin never asks for a license and has no locked features.

== Changelog ==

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

