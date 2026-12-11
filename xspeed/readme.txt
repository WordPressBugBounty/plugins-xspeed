=== xSpeed Cache: AI-Powered Performance Hub with MCP, Caching & CDN ===
Contributors: asif2bd, wpdevteam, seakashdiu, tushar284, hurayraiit, alimuzzamanalim
Tags: cache, performance, page speed, optimization, mcp
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A complete WordPress caching plugin: page cache, object cache, CDN, database cleanup and Core Web Vitals optimization, plus a built-in MCP server.

== Description ==

Your visitors decide to stay or leave in under 3 seconds. **xSpeed Cache** makes sure they stay.

Most caching plugins bury you in settings, charts and upgrade popups. xSpeed Cache does the opposite. Install it, flip one switch, and your site loads faster.

Built by the team at **WPDeveloper**, trusted by over 6 million WordPress users worldwide.

https://youtu.be/fYVy77GJDE4

= What This WordPress Caching Plugin Does =

xSpeed Cache caches your pages, shrinks your code, compresses your files and serves everything as fast as your server can. The result is faster pages, better Google PageSpeed scores and better Core Web Vitals, without hiring a developer.

= The Speed Advantage No Other Free WordPress Cache Plugin Offers =

When xSpeed Cache caches a page, the web server serves it directly, bypassing PHP entirely.

* **With xSpeed static cache:** 5 to 15ms response time
* **Without it (PHP-served cache):** around 85ms response time

That is up to **17x faster** page delivery on cache hits, set up automatically on Apache, nginx and LiteSpeed.

= Features at a Glance =

https://youtu.be/LlIb3XuQ-mo

**AI Assistants and the WordPress MCP Server**

xSpeed Cache ships a WordPress MCP server, so Claude or any other MCP client can inspect and tune your site through the same tools the dashboard uses. Every action is limited to what you allow when you connect.

* Set up an AI connection from the MCP card on the Overview
* Read-only connections can read status, while write actions stay refused
* An AI assistant cannot write credentials unless you grant that permission when connecting
* WP-CLI parity: `wp xspeed purge`, `wp xspeed preloader status`, `wp xspeed score run`, `wp xspeed optimize` and `wp xspeed settings list|get|update`
* The `optimize_site` tool measures the site, applies recommended settings one at a time, re-checks the page after each change and reverts anything that breaks it

**Disable Bloat**

* Disable dashicons on the frontend
* Remove oEmbed, RSS feeds, XML-RPC, jQuery Migrate and REST API authentication headers

**AI-Powered Site Audit (Pro)**

xSpeed Pro scans your site and tells you which performance features will help the most, with severity ratings and concrete reasons.

**Page Caching**

Pages are saved as static HTML files and served before WordPress loads. The cache rebuilds itself when you publish a post, switch themes or update a plugin.

* Static-file rewrite path that bypasses PHP entirely for a 5 to 15ms TTFB
* Auto-purge on publish, update, comment and theme change
* One-click cache purge from the admin bar
* Exclude specific URLs such as `/cart`, `/checkout` and `/my-account`
* Set your own cache expiry, from 1 to 720 hours
* Separate mobile cache for phone and tablet visitors
* Per-post cache rules with custom expiry, or disable caching for individual posts

**Code Minification**

* Minify HTML, CSS and JavaScript
* Combine CSS and JS files to reduce HTTP requests
* Defer or delay JavaScript so it does not block page rendering
* Async CSS loading
* Removes `?ver=` query strings from asset URLs (generated files under `wp-content/uploads` keep theirs, so a page-builder or consent-banner edit still reaches returning visitors)
* Safe-minify skips already-minified files and falls back if anything looks off

**GZIP Compression**

* Auto-configures GZIP on Apache and LiteSpeed
* Shows a ready-to-paste config snippet for nginx and IIS
* Detects if your server already has GZIP active, so there is no double-configuration

**Lazy Load Images, Videos and Iframes**

* Lazy load images, iframes and videos so they load when a visitor scrolls to them
* Adds missing image sizes so the layout does not jump

**Font Optimization**

* Adds `font-display: swap` so text is visible immediately while fonts load
* Preloads above-the-fold font files
* Removes the blank-text flash caused by slow Google Fonts responses
* Optionally loads Google Fonts stylesheets without blocking the first paint, leaving icon fonts such as Material Icons as they are
* Optionally adds `font-display: swap` to the fonts in the CSS xSpeed minifies

**Browser Cache**

* Sets `Cache-Control` and `Expires` headers for images, CSS and JS, with no manual configuration

**Cache Preloader**

* Sitemap-driven cache warmer, so the first visitor after a purge still gets a fast page
* Auto-warms the cache when you publish or update content

**Redis and Memcached Object Cache**

* Connect Redis or Memcached in seconds, as a drop-in persistent object cache
* View status and flush the object cache from the dashboard

**CDN and Cloudflare**

* Pull-zone URL rewriting for any CDN provider
* Cloudflare integration: connect your zone, auto-purge on publish and toggle development mode

**Database Cleanup**

* Optimize database tables
* Remove post revisions, spam, trash, transients and orphaned meta
* Schedule automatic cleanup

= Built to Handle WordPress Edge Cases =

* **Multisite ready.** Each site in the network gets its own cache and settings.
* **LiteSpeed server?** xSpeed Cache also clears the server's LiteSpeed cache whenever it clears its own. If the LiteSpeed Cache plugin is active, xSpeed Cache will not turn on its own page cache or the other features that overlap, so the two never run at once.
* **WooCommerce?** Logged-in customers and checkout pages are never cached.
* **WordPress Site Health.** xSpeed Cache adds its own check under Tools → Site Health.
* **Works on any server.** Apache, nginx, LiteSpeed, IIS and any standard PHP host.

= Designed for Everyone =

**Non-technical users:** A 3-step setup wizard configures the plugin in under 2 minutes. Settings save automatically.

**Developers:** REST API at `/wp-json/xspeed/v1/`, developer filters (`xspeed_skip_minify`, `xspeed_strip_asset_version`, `xspeed_cache_skip_for_post`, `xspeed_cache_expiry_for_post`), `WP_DEBUG` awareness, and a React 18 and TypeScript admin UI.

**Agencies:** Use the `xspeed_branding` filter to white-label the dashboard for clients.

= Private By Default =

xSpeed Cache stores no IP addresses and sets no tracking cookies. Out of the box, the only request it makes is a check to your own site's home URL to confirm GZIP is active, at most once an hour.

Usage analytics is optional. It starts when you click Apply & Continue in the setup wizard, which says so above the button, or when you turn it on in xSpeed Cache → Settings → Privacy & usage data. It sends your email address and display name, your site's setup and which xSpeed Cache features you use. Page content is never sent. See the External services section below for every service the plugin can contact.

If xSpeed Cache makes your site faster, please leave a review on WordPress.org.

== Installation ==

1. Upload the `xspeed` folder to the `/wp-content/plugins/` directory, or install the plugin through the WordPress Plugins screen directly.
2. Activate the plugin through the Plugins screen in WordPress.
3. Open xSpeed Cache from the admin menu. The 3-step setup wizard walks you through first-time configuration in under 2 minutes.
4. Settings auto-save, so there is no Save button to forget.

== Frequently Asked Questions ==

= Does this WordPress cache plugin work on my server? =

Yes. xSpeed Cache works on Apache, nginx, LiteSpeed, IIS and any standard PHP host. GZIP auto-configures on Apache and LiteSpeed, and a ready-to-paste config snippet is provided for nginx and IIS.

= Will it conflict with LiteSpeed Cache? =

No. xSpeed Cache detects the LiteSpeed Cache server module and steps back to avoid conflicts.

= Is it safe for WooCommerce? =

Yes. Logged-in customers and checkout pages are never cached, and you can exclude specific URLs such as `/cart`, `/checkout` and `/my-account`.

= Does it support multisite? =

Yes. Each site in the network gets its own cache and settings.

= Is this a WordPress MCP adapter? =

Not exactly. A WordPress MCP adapter usually exposes core WordPress data. The xSpeed Cache MCP server exposes the performance tools this plugin owns, such as cache purging, preloader status, score runs and settings reads and writes, so an assistant works on speed rather than on content.

= Can I connect Claude to it? =

Yes. A WordPress MCP Claude connection uses OAuth discovery, and the MCP server appears on the Overview as a capability card so you can set it up without hunting for a panel. Read-only connections stay read-only.

= Is xSpeed Cache the best free WordPress cache plugin? =

That is for you to judge, but here is the honest basis for comparison. The static-file rewrite path serves cached pages before PHP loads, across Apache, nginx and LiteSpeed, which most free plugins do not do. Object caching, CDN support and database cleanup are included rather than reserved for a paid tier.

= Can it replace my separate WordPress page speed plugin and CDN plugin? =

In most cases yes. Page caching, minification, GZIP, lazy loading, font optimization, browser caching, object caching, WordPress CDN support and database cleanup are all in one plugin, so you are not stacking a WordPress page speed plugin on top of a cache plugin on top of a database tool.

= Will it help my Core Web Vitals? =

It targets the parts a plugin can influence. The static cache improves server response time, the LCP preload picks the largest image on the page rather than the first, lazy loading defers offscreen media, and the automatic Cumulative Layout Shift fix stops the layout jumping. Page weight and DOM size are reported to you, since only a person can fix those.

= What is the MCP server for? =

The MCP server lets an AI assistant connect to your site and use the same tools the dashboard uses, such as purging cache, checking preloader status, running a score and reading or updating settings. Read-only connections stay read-only, and credentials cannot be written unless you explicitly grant that permission when connecting.

= Will this break my site? =

Very unlikely. xSpeed Cache includes safety checks for every optimization: minification falls back to the original if anything looks off, and the cache bypasses logged-in users, admin pages, AJAX and REST requests automatically. If something ever looks wrong, you can toggle any feature off individually.

= How do I clear the cache? =

Click **Purge** in the xSpeed Cache dashboard, or use **Purge xSpeed Cache** in your admin bar. The cache also clears itself automatically whenever you publish or update content.

= Can I use xSpeed Cache alongside Cloudflare? =

Yes. The built-in Cloudflare module connects your zone and auto-purges Cloudflare's cache whenever xSpeed Cache purges its own, so both caches stay in sync.

= Can I disable minification temporarily for debugging? =

Yes. Either toggle the option off in the admin UI, enable `WP_DEBUG` (xSpeed Cache automatically skips HTML minification when debug is on), or use the `xspeed_skip_minify` filter.

= Does xSpeed Cache send my data anywhere? =

By default, no. The only request is a check to your own site's home URL to confirm GZIP is active. Everything else, including usage analytics, compatibility rule updates, speed tests, xSpeed Scan, Cloudflare and click-to-play video posters, runs only after you turn it on or press a button. Each service is listed in the External services section.

== Screenshots ==

1. Overview — cache status, hit ratio, cached pages, cache size, and average time saved at a glance.
2. Optimization — minify, compress, lazy-load, resource hints, fonts, and bloat control in one place.
3. Advanced Cache — cache 404s, search results, feeds, and the REST API, plus custom rules and maintenance bypass.
4. Browser Cache — Cache-Control and Expires headers with separate TTLs for static assets and HTML.
5. Health & Insights — diagnostics, hit ratio, cache coverage, and rule-based suggestions you can apply in one click.
6. MCP Server — control this site's cache from Claude and other AI agents over a token-scoped connection.
7. AI Provider — choose OpenAI, Anthropic, Google Gemini, or OpenRouter and set the model powering the AI features.
8. Migration — import settings from WP Rocket, W3 Total Cache, WP Super Cache, or LiteSpeed Cache.

== External services ==

Out of the box, xSpeed Cache contacts only your own site (the gzip probe below). Every other service on this list runs only after an administrator turns it on, connects it or presses a button. None of them runs on a fresh install.

Usage analytics starts only after an administrator agrees to it. The setup wizard's Configure step says that clicking Apply & Continue shares usage data, with a "What we collect?" link that lists it. Skip the step and nothing is sent. xSpeed Cache → Settings → Privacy & usage data turns it on or off at any time. Turning it off stops all sending and clears the scheduled send. The deactivation survey is separate and sends nothing unless you click Submit. xSpeed Scan runs only when you press Scan, and speed tests only when one is started from WP-CLI or by an MCP client you connected. Neither runs on a schedule.

= Compatibility rules (app.xspeedcache.com) =

* **What it does:** Downloads a signed list of scripts that Defer JS and Delay JS must leave alone, so a fix for a script that breaks reaches your site without waiting for an xSpeed update. The list can only keep more scripts unchanged; it cannot change your settings.
* **When it runs:** Only after an administrator turns on xSpeed Cache → Tools → Compatibility rules → Download compatibility rule updates. It is off by default. After that, once a week, once after each xSpeed update, and when you press refresh in WP-CLI. Turning it off stops all requests.
* **What is sent:** A plain HTTPS `GET` whose user agent names the xSpeed version. No site address, cookies or visitor data.
* **Where the request goes:** app.xspeedcache.com, operated by WPDeveloper. [Terms](https://wpdeveloper.com/terms-and-conditions/), [Privacy](https://wpdeveloper.com/privacy-policy/).

= Self-hosted gzip probe =

* **What it does:** Sends one `GET` request with `Accept-Encoding: gzip` to your site's home URL, to see whether your server already gzips responses. Only the `Content-Encoding` header is read.
* **When it runs:** When the dashboard loads server status, at most once an hour.
* **Where the request goes:** Your own site. Nothing is sent anywhere else.

= Third-party files (hosts you list) =

* **What it does:** Downloads CSS and JavaScript files from other hosts and keeps a copy on your site, so visitors load the copy.
* **When it runs:** Only after an administrator turns on xSpeed Cache → Optimization → Third-party files. It is off by default. After that, a file is downloaded a minute or so after a page that uses it is first built, and checked again every 7 days (you can change this).
* **Where the requests go:** Only to the hosts on the list in that screen, which starts with cdnjs.cloudflare.com, cdn.jsdelivr.net, unpkg.com, code.jquery.com, ajax.googleapis.com, use.fontawesome.com, maxcdn.bootstrapcdn.com, stackpath.bootstrapcdn.com and cdn.datatables.net. A host you remove from the list is never contacted. An empty list contacts nobody.
* **What is sent:** A plain `GET` for the file, with no cookies, no site address and no visitor data.
* **Limits:** HTTPS only, files up to 1 MB by default, and CSS or JavaScript only.

= xSpeed Hub (app.xspeedcache.com) =

* **What it does:** Lets you manage this site, with other sites, from one xSpeed Hub account and one AI connection.
* **When it runs:** Only after an administrator connects the site to xSpeed Hub from xSpeed Cache → AI & agents. A site that was never connected makes no Hub requests.
* **What is sent:** The site URL and this site's MCP token, which the Hub uses to call the site's own MCP endpoint. The token is sent when the site is connected, when the connection status is checked, when the token changes (Rotate, or Connect after Disconnect), when you disconnect, and with speed-test requests you start.
* **After an xSpeed Scan:** When a scan you run from the plugin finishes on a connected site, the site sends the Hub that scan's id, so the Hub can compare it with the site's earlier scans. Only the id and the site URL are sent. The Hub reads the report from the scan service itself.
* **When xSpeed Cache is deactivated:** While the site is connected to xSpeed Hub, deactivating xSpeed Cache sends the Hub the site URL once, so the Hub shows the plugin as inactive instead of the site as down. Nothing else is sent.
* **When a plugin changes:** While the site is connected to xSpeed Hub, adding, activating, deactivating, updating or deleting a plugin sends the Hub that plugin's slug (its folder name) and the site URL, once per change, with all the changes from one page load in one request. No licence keys or download links are sent.
* **Plugin management from the Hub:** When the site connects to the Hub, the Hub hands it a key. A site connected before this asks the Hub for one on its own: in the background after an administrator opens the dashboard (at most every 15 minutes) and once a day, it sends the site URL, a public key it made for the request, a random number and an expiry. Nothing appears in the dashboard. A person with plugin access in your Hub workspace approves the request there, and only then does the Hub send the key back, locked so that only this site can open it; the site then sends a short confirmation. It stops asking once it has the key. "Upgrade permission" in the Hub still works too: an administrator's browser passes through this site's admin and back to the Hub. With that key the Hub can install, update, activate, deactivate and remove plugins on this site when a member of your Hub workspace with plugin access asks for it. Each change needs its own one-time approval signed with the key. The site stores the key encrypted and never sends it anywhere. It deletes the key when the site disconnects, when the last connected administrator disconnects, is removed or stops being an administrator, and when the plugin is uninstalled.
* **Where the request goes:** app.xspeedcache.com, operated by WPDeveloper.
* **The broker URL:** The AI & agents screen also shows an api.xspeedcache.com address that you can paste into an AI client. The plugin never contacts that address. Only your AI client does, and only if you set it up that way.
* **Terms and privacy:** [Terms](https://wpdeveloper.com/terms-and-conditions/), [Privacy](https://wpdeveloper.com/privacy-policy/).

= Usage analytics and deactivation survey (send.wpinsight.com) =

* **What it does:** Tells WPDeveloper which WordPress setups and xSpeed features are in use, so we can fix what breaks.
* **When it runs:** Only after an administrator clicks Apply & Continue in the setup wizard or turns on usage data in Settings → Privacy & usage data. It checks once a day and sends only what changed since the last send, and sends once more when the plugin is deactivated.
* **What is sent:** The site URL and name, WordPress and PHP versions, site language, charset, text direction, multisite status, server software, active and inactive plugins, theme name and version, the xSpeed version, xSpeed's own settings, and which plugin installed xSpeed (for example Essential Addons), or "unknown" when no plugin recorded that it did. The send when you turn the switch on, and the one at deactivation, also include the email address and display name of the administrator who did it. The daily send runs without a logged-in user, so it has no email or name. Page content is never sent.
* **Deactivation survey:** If you pick a reason and click Submit when deactivating, the reason and any text you typed are sent. With analytics off, the survey sends only the reason, your text, the site URL, the WordPress, PHP and xSpeed versions, which plugin installed xSpeed (or "unknown"), and the date. Skip & Deactivate sends nothing.
* **Where the request goes:** send.wpinsight.com, operated by WPDeveloper. [Terms](https://wpdeveloper.com/terms-and-conditions/), [Privacy](https://wpdeveloper.com/privacy-policy/).

= Speed tests: Google PageSpeed Insights and GTmetrix =

* **What it does:** Measures a page with Google PageSpeed Insights or GTmetrix for WP-CLI, MCP clients and optimize runs.
* **When it runs:** Only when a speed test is started from WP-CLI or by an MCP client you connected. There is no schedule and no dashboard button. A GTmetrix test that is still queued is checked when you open its status, for at most 30 minutes.
* **What is sent:** The URL of the page being tested, the test strategy (mobile or desktop) and, if you entered one, your API key. GTmetrix always needs your own key.
* **Where the request goes:** www.googleapis.com (Google PageSpeed Insights: [Terms](https://developers.google.com/terms), [Privacy](https://policies.google.com/privacy)) or gtmetrix.com (GTmetrix: [Terms](https://gtmetrix.com/tos.html), [Privacy](https://gtmetrix.com/privacy.html)), whichever provider you chose.

= xSpeed Scan (xspeedcache.com) =

* **What it does:** Grades the site across speed, delivery, assets and stack, with a fix for every failed check.
* **When it runs:** Only when an administrator presses Scan, or an AI agent you connected runs the scan command.
* **What is sent:** The URL to scan, the test strategy, and whether the report should be listed. The scan service then loads that URL like any visitor would.
* **Who can see the report:** For a site that is not connected to xSpeed Hub, the report is listed on a public page for that domain. For a connected site, it is unlisted: kept off the public page, but anyone with its link can open it.
* **Where the request goes:** xspeedcache.com/api/scan, operated by WPDeveloper. [Terms](https://wpdeveloper.com/terms-and-conditions/), [Privacy](https://wpdeveloper.com/privacy-policy/).

= Cloudflare API (api.cloudflare.com) =

* **What it does:** Purges Cloudflare's cache for your zone, turns development mode on or off, and checks your credentials.
* **When it runs:** Only after an administrator enters Cloudflare credentials and turns the integration on. It then runs when you press Purge, Verify or Development mode, and each time xSpeed clears its own cache if "Clear Cloudflare with xSpeed" is on.
* **What is sent:** Your API token (or email and Global API key), your zone ID, and the URLs to purge.
* **Where the request goes:** api.cloudflare.com, operated by Cloudflare. [Terms](https://www.cloudflare.com/website-terms/), [Privacy](https://www.cloudflare.com/privacypolicy/).

= YouTube video posters (i.ytimg.com) =

* **What it does:** "Click-to-play videos" (off by default) replaces YouTube embeds with a poster image and a play button.
* **When it runs:** On pages with a YouTube embed, once the option is on. The request comes from your visitors' browsers, not from your server.
* **What is sent:** The browser requests the video's poster image, so YouTube receives the visitor's IP address, browser details and the video ID. The full YouTube player, which sends more, loads only when the visitor clicks play.
* **Where the request goes:** i.ytimg.com, operated by Google. [Terms](https://www.youtube.com/t/terms), [Privacy](https://policies.google.com/privacy).

= Setup walkthrough video (www.youtube-nocookie.com) =

* **What it does:** Plays the xSpeed Cache setup walkthrough from the Overview screen in the dashboard.
* **When it runs:** Only when an administrator presses play or picks a chapter. The poster image ships with the plugin, so opening the dashboard contacts nobody. Closing the player removes it.
* **What is sent:** The administrator's browser loads the YouTube player for that one video, so YouTube receives the browser's IP address, browser details and the video ID. "Watch on YouTube" opens youtube.com in a new tab.
* **Where the request goes:** www.youtube-nocookie.com, operated by Google. [Terms](https://www.youtube.com/t/terms), [Privacy](https://policies.google.com/privacy).

= Local Analytics (www.googletagmanager.com) =

* **What it does:** "Serve Google Analytics from this site" (off by default) downloads the Google Analytics 4 script, gtag.js, that your pages already load, and serves it from your uploads folder with your own cache headers.
* **When it runs:** Only after an administrator turns the option on. The script for each measurement ID found on your pages is downloaded in the background, then again once a day. Never during a visitor's request.
* **What is sent:** A `GET` request for `https://www.googletagmanager.com/gtag/js?id=<your measurement ID>`. No data about your site's visitors is sent. Your pages keep sending analytics data to Google exactly as they did before.
* **Where the request goes:** www.googletagmanager.com, operated by Google. [Terms](https://marketingplatform.google.com/about/analytics/terms/us/), [Privacy](https://policies.google.com/privacy).

= Image size lookup for images on other sites =

* **What it does:** "Add missing image sizes" (on by default) adds width and height to images that lack them, so the page does not jump as they load. Images in your media library are measured locally. For an image hosted on another site, xSpeed Cache reads the start of the file to get its size.
* **When it runs:** Only while the cache is being warmed by the preloader, a cron task or WP-CLI, never during a visitor's request. Each URL is looked up once and the result is stored.
* **What is sent:** A `GET` request for the first 32 KB of the image, from your server to the site hosting it. No data about your site or visitors is sent.
* **Where the request goes:** The host of each image, which you chose by putting the image on your page. To turn the lookup off, use `add_filter( 'xspeed_lazy_remote_dimensions', '__return_false' );` or turn off "Add missing image sizes".

== Source code ==

`assets/admin.js` and `assets/admin.css` are built from the uncompressed TypeScript and React source of the admin interface, which ships in the plugin's `src/` folder.

== Third-party libraries ==

This plugin bundles the following GPL-compatible third-party libraries:

= matthiasmullie/minify =

Used for CSS and JavaScript minification.

* Source: https://github.com/matthiasmullie/minify
* License: MIT

= matthiasmullie/path-converter =

Dependency of `matthiasmullie/minify`.

* Source: https://github.com/matthiasmullie/path-converter
* License: MIT

= React / React DOM / Scheduler =

Used for the xSpeed Cache admin interface bundle.

* Source: https://github.com/facebook/react
* License: MIT

= lucide-react =

Used for admin interface icons.

* Source: https://github.com/lucide-icons/lucide
* License: ISC

== Changelog ==

= [1.5.2] – 2026-12-10 =

**The object cache uses less Redis memory and costs less on every request, stores can load WooCommerce files only on store pages, and saving a product clears only the pages that show it.**

Object Cache:
- New: An optional maximum lifetime for cached values, and igbinary storage when the PHP extension is installed.
- Improved: Redis keys are as short as Redis Object Cache's, so the same values take less Redis memory. Sites move to the new keys on their own after the update.
- Improved: A flush frees the old values from Redis within seconds instead of minutes.
- Improved: A flush no longer makes the next wp-admin page inspect the drop-in or re-run the GZIP and Browser Cache checks.
- Improved: Turning the object cache on deletes the transients left in the database, so they are not loaded twice.
- Fixed: The status shows Not reachable instead of Off when the cache is on but the server is down, names the server that refused a write, and clears that note once a connection test passes.
- Fixed: Test connection uses the client the site runs, and a refused Enable keeps the saved settings and says nothing was saved.
- Fixed: Values Redis kept while it refused writes as a read-only replica are no longer served after it accepts writes again.
- Fixed: Handing the object cache back to another plugin, and uninstalling, no longer empty a Redis database shared with other sites.
- Fixed: Turning the object cache off keeps the keys of another site whose prefix starts with this site's.
- Fixed: Uninstall removes the drop-in, xSpeed's wp-config.php lines and this site's Redis keys.

Caching:
- Improved: With "Clear only the pages a change affects" on, saving a product or a custom post type on a WooCommerce store clears only the pages that show it, including product grids, related products and upsells.
- Improved: Changing the Site Title, Tagline, Site Icon, date and time formats or Reading settings clears the cache.
- Fixed: A stuck or unreadable lock file no longer holds a post save or a visitor's page for up to 15 seconds.
- Fixed: A purge that could not remove every cached page says so in the log and on the next admin screen, instead of reporting "Cache purged".
- Fixed: The preloader keeps its crawl through an object cache flush.

Optimization:
- New: Bloat Control can load WooCommerce scripts and styles only on store pages, and on pages with a store block, shortcode or widget.
- New: An opt-in Compatibility rules module in Tools downloads a signed list of scripts that Defer JS and Delay JS must leave alone, between releases.
- Improved: A front-end page view loads less PHP, because admin, REST and CLI code now loads only when it is needed.
- Fixed: Combine CSS and Combine JS keep per-page and per-post files out of the bundle, keep scripts left out of the bundle running in their place, and combine before the CDN rewrite.
- Fixed: Third-party files run before Combine CSS on pages that are not cached.

Dashboard & Admin UX:
- Improved: Health & insights shows xSpeed Scan as the one speed report. The separate PageSpeed and GTmetrix test screens are gone; both tests still run from WP-CLI, MCP clients and optimize runs.
- Improved: The Overview grade comes from the latest xSpeed Scan.

Reliability:
- Fixed: Uninstall removes every row xSpeed added, on every site of a network, including the AI connection secrets.
- Fixed: A missing plugin file shows a notice in wp-admin instead of taking the dashboard down.
- Fixed: The Cloudflare and GTmetrix calls never follow a redirect with an API key attached.

AI / MCP:
- Fixed: List commands run from an AI client return their rows again.

Privacy:
- Improved: For sites that opted in to usage data, the data now says which plugin installed xSpeed Cache. The readme and the setup wizard list the field.

= [1.5.1] – 2026-12-07 =

**Filter, search and form requests that return JSON work again, Minify HTML never caches a blank page, and settings screens always show what is stored.**

Optimization:
- Fixed: xSpeed no longer rewrites POST or JSON responses, so filter plugins such as FacetWP that post to the page URL get their results instead of an empty error.
- Fixed: Minify HTML on a very large page no longer caches and serves a blank page.
- Fixed: Minify CSS and JS read only the file being minified and the small images and fonts it uses from wp-content or wp-includes, never a server file named in inline code or an @import.
- Fixed: The update deletes every minified file once and rebuilds the pages that use them, so a server file an earlier version copied into one is no longer public.
- Fixed: A CDN URL with anything beyond a host, port and path in it, such as a quote, is no longer written into pages.
- Fixed: Minify JS and Combine JS leave scripts that load their own files from beside them where they are, so features such as a two-factor QR code load again.
- Fixed: Lazy Videos play videos that a player keeps inside its own element, play on the first press, and leave blob: and data: sources alone.
- Fixed: A domain typed without https:// in Other domains to connect early is saved as https://, and a host with a port is kept.

Dashboard & Admin UX:
- Fixed: Settings screens show what is stored after slow, lost or out-of-order saves. A change undone just before a save finished, or made as the page reloaded, is kept. A save with no answer is checked against the stored value, and a save that failed as you left a screen is reported on the next one.
- Fixed: A module an add-on locks after its licence ends can still be switched off.
- Fixed: The dashboard can be translated with Loco Translate.

Object Cache:
- Fixed: While Redis is not in use, a plugin that starts the object cache a second time no longer causes a fatal error. Transients are saved in the database meanwhile.
- Fixed: While Redis is not in use, writing a value that is already stored, or changing a counter by zero, is no longer reported as a failed write.

AI / MCP:
- Fixed: A command flag sent as "false", "no" or "off" is read as off, and an unclear value is refused before anything runs.
- Fixed: AI clients get only the scopes shown on the consent screen, and the screen says what each scope allows.
- Fixed: When a Hub upgrade link comes from a different Hub account, the page names the account the site is connected to.

Migration:
- Fixed: The WP Rocket import brings over a sitemap URL the Preloader can fetch, and lists the sitemap as skipped when it has no full address.
- Fixed: An import request with an invalid value for switching off the source plugin is refused instead of being read as off.
- Fixed: The import notice shows values read from the source plugin's settings as text.
- Fixed: The profile import notice counts modules that were refused as not imported.

= [1.5.0] – 2026-11-30 =

**Manage plugins and licences on your sites from xSpeed Hub, and a faster, safer object cache with TLS, replicas, Sentinel, Cluster and a one-click switch from Object Cache Pro.**

Object Cache:
- New: Connects to Redis over TLS, with client certificates when the server asks for them.
- New: Connects to a primary with replicas, to Sentinel or to Cluster. Reads can go to a replica, and on Cluster all of a site's keys stay on one node.
- New: Switching from Object Cache Pro on the same Redis server takes one click. It backs up the old drop-in, warms the cache, and offers to clear the old keys afterwards, including under a shared prefix. Restoring is all or nothing.
- New: Site Health checks, a dashboard widget, a Query Monitor panel and a flush log show what the object cache is doing and who cleared it.
- New: Add-ons can extend the object cache drop-in, tune replica reads and failover, and add their own card to the Object Cache page.
- Improved: The Object Cache page has one status card with every action. Connection settings open in a side panel and are saved only after the connection test passes. Rarely needed options are folded under More options.
- Improved: On a single server without TLS, Test connection uses the Redis client the site chose. A failed connection names the reason, and the server for most failures.
- Improved: Purge All says whose object cache it left alone.
- Improved: The plugin remembers who owns object-cache.php, so admin pages no longer read the whole file on every load.
- Improved: Visitor pages do less work. Settings labels are no longer translated on the front end, migrations and checks run only when something changed, and xSpeed's own options load with WordPress's options, so uncached pages make far fewer database queries and cached pages make none.
- Fixed: A Redis server that stops answering no longer holds pages up. A page waits at most one read timeout, then pages skip Redis until it answers again.
- Fixed: Writes that Redis refuses, for example when it is full or read-only, are reported instead of being treated as saved.
- Fixed: Values written while Redis was not answering are retired once it answers again, and a flush that times out leaves its retry marker in place.
- Fixed: Values keep their type when read back, `incr` and `decr` follow WordPress core, and the CLI refuses a value it would have to round.
- Fixed: A value Memcached refuses for its size is kept for the rest of the page.
- Fixed: On Memcached, a server that stops answering holds a page for at most one read timeout instead of up to a minute or more, a late reply is never read as another key's value, transients that last over 30 days are kept, and long keys or keys with spaces are cached.
- Fixed: On multisite, a purge clears only that site's object cache.
- Fixed: xSpeed never flushes another plugin's object cache, and never saves W3 Total Cache's or LiteSpeed's settings during a switch.
- Fixed: An enable or switch that xSpeed refuses saves nothing, and always names the reason and the plugin that owns the drop-in.
- Fixed: Disabling the object cache keeps every Redis setting your host put in wp-config.php.
- Fixed: On hosts with a read-only wp-config.php, the saved settings are used.
- Fixed: `wp xspeed objcache status` no longer says the cache is storing nothing when it is not connected.
- Fixed: While the object cache is on, a connection change saved through the REST API, WP-CLI or MCP is tested first and refused with the reason when it fails, instead of saving a server the site cannot reach.
- Fixed: The settings xSpeed wrote to wp-config.php follow a new save, so Enable no longer connects to the old port.
- Fixed: Disabling the object cache also removes the salt and other lines xSpeed wrote to wp-config.php.
- Fixed: The object cache key prefix is used as typed instead of HTML-escaped.
- Fixed: Saved secrets show only as set or not set, never partly.
- Fixed: The wp-config.php snippet shows a placeholder instead of the saved Redis password in the dashboard, WP-CLI, the REST API and MCP. Import previews no longer show another plugin's Redis password either.
- Fixed: Test connection and Save refuse a hidden password when the server changes, so the saved password is never sent to a different server. On multisite only a network admin can change the network's object cache connection.

Caching:
- Improved: The Cache page orders its cards by family and shows On, Off or Locked on its cards. The "on" count includes add-on cards.
- Improved: Module settings load in one query, and admin pages load the options they need up front.
- Fixed: A purge says when it could not remove a page or its files, instead of reporting the cache as cleared, and `wp xspeed cache purge-url` ends with an error when a cached copy was kept.
- Fixed: A cache folder that cannot be listed is reported as not cleared, not as empty.
- Fixed: A page built just before a CSS/JS purge is no longer cached with links to files the purge removed.
- Fixed: CSS and JS files that edge-cached pages still link to are kept until those pages expire, and failed bundle repairs are retried.
- Fixed: On a subdirectory multisite network, purging the main site no longer touches the subsites' cache.

Images & Resource Hints:
- New: When an add-on supplies measured image loading, the main image's preload and each image's lazy loading follow the measurement.

AI / MCP:
- New: `wp xspeed plugins` installs, activates, deactivates, updates and removes plugins, also over MCP. Installs come from wordpress.org, or from the WPDeveloper store with a checksum. A remote install or update needs a one-time approval signed by xSpeed Hub; activate, deactivate and remove need that or the owner's approval in wp-admin. Changes run one at a time, and an activation or update that stops the homepage or REST API from answering is switched off again.
- New: A site gets the key that checks Hub approvals when it connects. A site connected earlier asks the Hub for plugin management by itself, with nothing added to wp-admin, and the Hub owner approves it there. Upgrade permission in the Hub still works too.
- New: `wp xspeed licences` lists, activates and deactivates the licences of plugins on the site that use the WPDeveloper licensing library 2.4 or later, and `licences set-key` stores a key the Hub already activated.
- New: Almost every WP-CLI action now has its own MCP tool, so xSpeed Hub can reach them, including object cache settings, the flush log, cache listings and preloader settings.
- New: Switching from another object cache plugin, and back, also works over MCP and from xSpeed Hub. On multisite, `flush_object_cache` can flush just the site it was called on.
- Improved: The Hub gets a short notice when xSpeed Cache is deactivated, so it no longer reports the site as down.
- Fixed: A site admin no longer sees a network admin's connection token, and Rotate gives them one of their own.
- Fixed: An altered sign-in or connect link is refused, not cleaned up into a valid one.
- Fixed: A Hub account email that WordPress changed on an older connect is repaired automatically.
- Fixed: On multisite, only a network admin can flush every site's object cache, turn the object cache or page cache on or off, or change settings that apply to the whole network, from wp-admin, MCP or xSpeed Hub. A site admin's Flush clears only their own site, and the Object Cache card shows as managed by the network admin.
- Fixed: On multisite, Optimize database touches only the site's own tables: a subsite no longer reaches other sites' tables whose prefix starts the same way, and a main-site admin no longer optimizes the whole network.

Dashboard & Admin UX:
- New: The Overview has a setup walkthrough video with chapters, also linked from the footer. YouTube loads only when you press play, and hiding help links in white-label hides it.
- Fixed: Opening a dialog no longer shifts the dashboard down by the height of the admin bar.
- Fixed: On narrow screens, a setting's control wraps under its label.
- Fixed: A setting changed just before leaving the screen is saved, a save the server refuses shows the stored value again with its reason, and a number outside its range says which numbers are allowed.
- Fixed: On tablets and phones the top bar keeps every button inside it, and the navigation drawer keeps keyboard focus inside while it is open.
- Fixed: A Copy button with nothing to copy is disabled and no longer says Copied.

= [1.4.10] – 2026-11-22 =

**Header dropdowns work again with Turbo Render, and AI assistants can connect when REST is limited to logged-in users.**

Optimization:
- Fixed: With Turbo Render on, header dropdown menus open fully and their links work again on pages where hidden sections come before the header. A section that holds a dropdown is never collapsed, and the above-fold count is kept for each screen size.
- Fixed: HTML minification keeps the space between inline tags, and around meta and link tags in the body, so words no longer run together.

Caching:
- Fixed: A visitor whose `wordpress_no_cache` cookie was set by another plugin no longer gets a cached page, and the cookie is left in place.
- Fixed: The static-rewrite check no longer fails on a stale X-Powered-By header or a missing ETag, and it says why when it cannot confirm the rules.

AI / MCP:
- New: `wp xspeed plugins list`, also an MCP tool, lists every plugin with its version, status, available update and source. On a site connected to the Hub, a plugin change sends the Hub a short notice.
- Fixed: AI assistants can connect when REST API for logged-in users only is on.
- Fixed: Changing an object cache connection field over MCP needs the configure permission.
- Fixed: Another site can no longer show the MCP sign-in page inside a frame.

Dashboard & Admin UX:
- Improved: The setup wizard asks to share usage data with a notice above Apply & Continue, and "What we collect?" lists what is sent and where. Skip sends nothing.

= [1.4.9] – 2026-11-18 =

**Turbo Render is on for every site, and Google Fonts load without blocking.**

Optimization:
- New: Load Google Fonts without blocking, and Show text while theme and plugin fonts load. The Balanced preset turns both on. Icon fonts, and fonts a plugin keeps out of optimization, stay blocking. The Fonts panel says when a switch is on but the page cache or Minify it works through is off.
- New: Also defer jQuery and inline scripts, under Defer JavaScript. Inline scripts join the same queue and still run in page order. A page that can't be deferred safely, and the login page, are left as written. It is off by default.
- New: Include early lazy images in size ranking, under Resource Hints. When a theme or page builder lazy-loads the main image, it can still get the preload. It is off by default.
- Improved: Turbo Render is on by default for every site that has not turned it off, and the update clears cached pages once so visitors get it. It stays off by default while WP Rocket is active, and the panel says why.
- Improved: An add-on can give Turbo Render each section's measured height in place of the 800 px estimate.
- Fixed: With Turbo Render on, same-page links, and a page script's scroll to an element such as a form error, land on their target, including on themes with smooth scrolling. Back, Forward and reload return visitors to where they were.

Caching:
- Fixed: On hosts that disable `fpassthru`, a cached page served by PHP no longer returns a 500 error.
- Fixed: With Cache pages for shoppers with a cart on, the mini-cart, login and register forms in a cart copy no longer carry another shopper's nonces.

AI / MCP:
- Fixed: A refresh answer lost on the network can be retried, and a copied refresh token is caught and revoked.
- Fixed: A call that arrives while another sign-in holds the lock is refused instead of minting a second token.

Dashboard & Admin UX:
- Improved: Settings saved from the dashboard, the CLI and MCP go through the same checks, and one call can save several modules.
- Fixed: The setup wizard's summary lists the main-image preload and both font settings it turns on.
- Fixed: On hosts with `open_basedir` set, admin pages no longer show PHP warnings from server and log detection.
