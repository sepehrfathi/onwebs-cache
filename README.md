# OnWebs Cache

Fast, dependency-free **static page cache for WordPress and WooCommerce**.

Pages are written to disk as plain HTML (plus a precompressed `.gz`) and served by the web server itself — through `.htaccess` rewrite rules on Apache / LiteSpeed, or a generated configuration snippet on **nginx**. No PHP, no database, no drop-in.

Made by **ویرا وب آریا (OnWebs)**.

[فارسی](#فارسی)

## Features

- **Static HTML cache served without PHP** — a cached page costs the server about as much as an image. Precompressed `index.html.gz` files are served with `gzip_static` (nginx) or directly (Apache).
- **nginx first-class** — `wp onwebs-cache nginx` prints a ready configuration that mirrors the plugin's own bypass rules exactly, plus a one-click test in the settings page.
- **Stale-while-rebuild** — when a page is purged, its previous copy is kept as `index-stale.html` and served for at most a few minutes (default 10) while the new copy is rebuilt *immediately* in the background. Visitors practically never wait for a page build.
- **Shoppers get cached pages too** (like WP Rocket) — visitors with items in their cart are served from cache; the mini-cart is filled by WooCommerce cart fragments. Logged-in users, password-protected posts and comment authors always bypass.
- **WooCommerce-aware purging** — orders, stock status, price changes (including scheduled sales and direct meta writes by importers), product/variation saves and term changes purge exactly the product, its categories (with parents and `/page/N/`), the shop and the home page. A stock-*quantity* change from an order only refreshes the product page (configurable).
- **Prioritised preloading** — purged pages first, then never-cached pages, then the oldest. Discovers URLs from posts, terms, category pagination and the Rank Math / Yoast / WordPress sitemaps. Yields to real visitors and to a busy CPU. Can be driven by a system timer (`wp onwebs-cache preload --run`).
- **Ignored tracking parameters** — `utm_*`, `gclid`, `fbclid`, `srsltid`, … are still served from cache.
- **Optional front-end optimisations** (risky ones off by default): defer JavaScript through the core loading-strategy API, lazy-load images, smart cart fragments, disable emojis, limit Heartbeat, jQuery Migrate removal, HTML minification, browser-cache headers.
- **WP Rocket migration** — `wp onwebs-cache import-wp-rocket` copies excluded URLs, cookies, parameters, mobile and lifespan settings.
- **WP-CLI**: `wp onwebs-cache purge|preload|status|rules|nginx|import-wp-rocket|stale-cleanup`.
- Clean uninstall. Persian (fa_IR) translation included.

## How it works

```
Visitor ──► web server ──(GET/HEAD, no bypass cookie, allowed URI, file exists)──► <cache>/<host>/<path>/index.html(.gz)
                │                                                        └─ else ──► index-stale.html(.gz) (≤ 10 min old)
                └──(otherwise)──► WordPress ──► page is built ──► stored for the next visitor
```

Response header `X-OnWebs-Cache`:

| Value | Meaning |
|---|---|
| `HIT` | Served by the web server from the cache. |
| `STALE` | Served by the web server from the previous copy while the page is rebuilt. |
| `MISS` | Built by PHP and stored. |
| `BYPASS (<reason>)` | Built by PHP and not stored (logged in, cart page, query string, …). `BYPASS (shopper session …)` means a visitor with a cart reached PHP; the web server normally serves them from cache. |

```bash
curl -sI https://example.com/ | grep -i x-onwebs-cache
```

## Installation

1. Download the [latest release](../../releases) or clone this repository into `wp-content/plugins/onwebs-cache`.
2. Deactivate any other page-cache plugin (see *Replacing WP Rocket* below).
3. Activate **OnWebs Cache**. On Apache/LiteSpeed the `.htaccess` rules are added; on nginx add the snippet (next section).
4. Optional: **Settings → OnWebs Cache**.

## nginx

nginx ignores `.htaccess`. Print the configuration and give it to the server owner (the plugin never writes nginx files):

```bash
wp onwebs-cache nginx                 # everything
wp onwebs-cache nginx --part=http     # map blocks: put once in http {}
wp onwebs-cache nginx --part=server   # put in the site's server {}, replacing "location / { try_files … }"
wp onwebs-cache nginx --strict-args   # serve the cache only when there is no query string at all
nginx -t && systemctl reload nginx
wp onwebs-cache nginx --test          # expects X-OnWebs-Cache: HIT
```

The snippet mirrors the plugin's rules: method GET/HEAD, empty query string or only ignored tracking parameters, no bypass cookie, URI not excluded (wp-admin, wp-json, wc-api, `.php`, payment-gateway returns, feeds, cart/checkout/account and your own exclusions), no rebuild header. It tries `index.html`, then `index-stale.html`, then WordPress. `gzip_static on` serves the `.gz` copies.

Notes:

- `add_header` inside `location /` stops server-level `add_header` lines (HSTS, security headers) being inherited there: copy them into that location.
- Remove any WP Rocket `rocket-nginx` include and other custom locations that would catch the same URLs first.
- After changing excluded paths, cookies or parameters in the settings, print and install the snippet again.
- Unlike the old 1.0.0 README line (`try_files …index.html`), never point `try_files` at the cache without these checks: logged-in users and POST requests would get cached pages.
- PHP matches bypass cookies by **name**; nginx and Apache match the whole `Cookie` header (names and values), so the server side is slightly stricter, never looser.

## Stale-while-rebuild

When a product is saved, an order changes stock or a price changes:

1. The affected pages' `index.html` (+ `.gz`) are renamed to `index-stale.html` (+ `.gz`) — atomically, so there is never a gap.
2. At the end of that same request, after the response has been sent (`fastcgi_finish_request`), the most important pages (product, home, shop, category page 1; up to *Pages rebuilt immediately*, default 4) are rebuilt with a loopback request. Everything else is queued with top priority for the preloader.
3. The new copy replaces the stale one. A build that started *before* the purge is never stored (it could show an old price or stock); its URL is queued again.

Web servers cannot read file ages, so the plugin deletes stale copies older than *Maximum age* (default 10 minutes) from every preload run, the hourly cron and a throttled shutdown sweep. If PHP traffic and the timer both stop, a stale copy can outlive the limit; the next run removes it.

Purge-all (settings, theme switch, plugin updates) deletes everything unless *Keep old copies on "purge all"* is on. Translation updates and settings that do not change the HTML no longer purge everything.

## Preloading on a CPU-limited server

WP-Cron runs the preloader at most every minute (with `DISABLE_WP_CRON` and a 5-minute system cron, every 5 minutes). On a busy shop use a system timer instead — run it as the web / PHP-FPM user, **never as root** (root-owned cache folders cannot be written by PHP):

```cron
* * * * * cd /path/to/wordpress && wp onwebs-cache preload --run --time=55 --quiet >/dev/null 2>&1
```

While the timer is active, WP-Cron only does housekeeping, so the two never run at the same time. Order: purged pages (always, unless the load is above 150% of the CPUs), purged pagination, never-cached pages, then pages older than *Refresh pages older than* (default 20 h — keeps WordPress nonces in forms valid). Lower priorities wait while visitors are active (20 s after the last uncached page view), build one page per run when the load is above 75% of the CPUs, and stop after a build slower than 8 s.

Set *Loopback IP* to `127.0.0.1` so rebuild and preload requests do not go through the CDN or public DNS (nginx must answer the site's name on 127.0.0.1:443).

## Visitors with a cart

With *Serve cached pages to visitors with a cart* on (default), the WooCommerce cart cookies no longer bypass the cache. Pages built while such a visitor reaches PHP are never stored, so cached HTML is always built without any visitor cookie. Requirements:

- The theme must update the mini-cart through WooCommerce cart fragments (most do). Elements rendered on the server per visitor (cart count without fragments, "recently viewed", wishlist counters) show the anonymous version.
- Anonymous page views must not set cookies (`curl -sI https://example.com/ | grep -i set-cookie`), and cookies listed in *Bypass cookies* (e.g. `digits`, `otino_session`) must not be set for every guest — otherwise nobody is served from cache.

## Replacing WP Rocket

1. `wp onwebs-cache import-wp-rocket --dry-run`, then without `--dry-run`. It copies `cache_reject_uri`, `cache_reject_cookies`, `cache_ignored_parameters`, `do_caching_mobile_files` and the lifespan, and warns about settings that have no equivalent (`cache_query_strings`, `cache_logged_user`). WP Rocket itself is not touched.
2. Deactivate WP Rocket. Make sure `wp-content/advanced-cache.php` (WP Rocket's drop-in) is gone and remove `define('WP_CACHE', true)` from `wp-config.php` if nothing else needs it. Delete `wp-content/cache/wp-rocket` and remove any `rocket-nginx` include from the nginx configuration — otherwise nginx keeps serving old WP Rocket files.
3. **File optimisation**: OnWebs Cache deliberately does not minify or combine CSS/JS. Use **Perfmatters** (or Autoptimize / Asset CleanUp) for minify CSS/JS, delay JavaScript and remove unused CSS. Never enable two minifiers.

## Hooks

| Hook | Type | Use |
|---|---|---|
| `onwebs_cache_skip_reason` | filter | Return a non-empty string to keep the current page out of the cache. |
| `onwebs_cache_html` | filter | Change the final HTML before it is sent and stored. |
| `onwebs_cache_bypass_cookies` | filter | Cookie names (substring match) that bypass the cache — used by PHP, `.htaccess` and nginx. |
| `onwebs_cache_excluded_uri_regex` | filter | Built-in "never cache" URI regexes. |
| `onwebs_cache_mobile_regex` | filter | Mobile user-agent regex (separate mobile cache). |
| `onwebs_cache_allowed_set_cookies` | filter | Cookies a page may set and still be stored (default `woocommerce_recently_viewed`). |
| `onwebs_cache_allowed_hosts` | filter | Host names that may create cache entries (default: home URL host and its www twin). |
| `onwebs_cache_sitemap_urls` | filter | URLs discovered from sitemaps. |
| `onwebs_cache_stale_max_age` | filter | Maximum age of a stale copy in seconds. |
| `onwebs_cache_preload_limit` | filter | Maximum URLs the preloader collects (default 3000). |
| `onwebs_cache_preload_idle_seconds` | filter | Seconds after the last visitor before low-priority preloading resumes (default 20). |
| `onwebs_cache_preload_max_load` | filter | Load average above which low-priority preloading builds one page per run (default 75% of CPUs). |
| `onwebs_cache_preload_hard_load` | filter | Load average above which even purged pages wait (default 150% of CPUs). |
| `onwebs_cache_preload_busy_seconds` | filter | A build slower than this stops the run (default 8). |
| `onwebs_cache_preload_pause_ms` | filter | Pause between low-priority builds (default 800). |
| `onwebs_cache_loopback_sslverify` | filter | Verify TLS on loopback requests (default false). |
| `onwebs_cache_purge_all` | action | Purge everything. |
| `onwebs_cache_purge_url` | action | Purge one URL. |
| `onwebs_cache_purge_post` | action | Purge a post and every listing that shows it. |
| `onwebs_cache_purged_all` | action | Fired after a full purge. |
| `onwebs_cache_purged_url` | action | Fired after one URL is purged. |

Defining `DONOTCACHEPAGE` (as many plugins do) also keeps a page out of the cache. Pages with WooCommerce notices are never stored.

## Requirements

WordPress 6.3+, PHP 7.4+ (tested up to 8.5). Apache / LiteSpeed / OpenLiteSpeed with `mod_rewrite`, or nginx (with `gzip_static`, included in most builds).

## Tests

```bash
php tests/run-tests.php
```

## License

GPL-2.0-or-later.

---

## فارسی

**کش آنوبز** (ساخت **ویرا وب آریا**) یک افزونه‌ی کش صفحه‌ی سبک و سریع برای وردپرس و ووکامرس است. هر صفحه یک بار ساخته می‌شود و به‌صورت فایل HTML (و نسخه‌ی فشرده‌ی `.gz`) روی دیسک ذخیره می‌شود. از آن به بعد وب‌سرور همان فایل را مستقیم و بدون اجرای PHP و دیتابیس به بازدیدکننده می‌دهد: روی Apache و LiteSpeed با `.htaccess` و روی **nginx** با پیکربندی‌ای که خود افزونه تولید می‌کند.

### امکانات

- **nginx**: دستور `wp onwebs-cache nginx` پیکربندی آماده‌ای چاپ می‌کند که دقیقاً همان قوانین افزونه را دارد (فقط GET/HEAD، بدون کوکی ورود، بدون آدرس‌های مستثنا مثل سبد خرید، تسویه، حساب کاربری، wp-json، wc-api و بازگشت درگاه پرداخت). افزونه هیچ‌وقت فایل nginx را تغییر نمی‌دهد؛ مدیر سرور آن را اضافه می‌کند و با `nginx -t && systemctl reload nginx` اعمال می‌کند. در صفحه‌ی تنظیمات دکمه‌ی «تست» هم هست.
- **نسخه‌ی قدیمی هنگام بازسازی (stale-while-rebuild)**: وقتی محصولی ویرایش می‌شود یا سفارشی موجودی را کم می‌کند، نسخه‌ی قبلی صفحه حداکثر ۱۰ دقیقه نمایش داده می‌شود و همان لحظه در پس‌زمینه صفحه‌ی جدید ساخته می‌شود؛ پس هیچ بازدیدکننده‌ای منتظر ساخت صفحه نمی‌ماند. برای تغییر موجودی و قیمت، فاصله فقط چند ثانیه است.
- **کاربران دارای سبد خرید هم صفحه‌ی کش‌شده می‌گیرند** (مثل WP Rocket)؛ سبد خرید کوچک با cart fragments ووکامرس به‌روز می‌شود. کاربران واردشده، نوشته‌های رمزدار و نویسندگان دیدگاه همیشه صفحه‌ی تازه می‌گیرند.
- **پاک‌سازی هوشمند ووکامرس**: سفارش، تغییر وضعیت موجودی، تغییر قیمت (حتی فروش زمان‌بندی‌شده و درون‌ریزی)، ذخیره‌ی محصول و متغیر، و تغییر دسته‌ها فقط صفحه‌های مرتبط را تازه می‌کنند: محصول، دسته‌ها و والدهایشان با صفحه‌های `/page/N/`، فروشگاه و صفحه‌ی اصلی.
- **پیش‌بارگذاری با اولویت**: اول صفحه‌های پاک‌شده، بعد صفحه‌هایی که هنوز کش نشده‌اند، بعد قدیمی‌ترها. آدرس‌ها از نوشته‌ها، دسته‌ها، صفحه‌بندی دسته‌ها و نقشه‌ی سایت (Rank Math / Yoast / وردپرس) جمع می‌شوند. وقتی بازدیدکننده روی سایت است یا CPU شلوغ است، کارهای کم‌اهمیت صبر می‌کنند.
- **فایل‌های فشرده‌ی آماده (`.gz`)** برای `gzip_static` در nginx.
- **انتقال از WP Rocket**: دستور `wp onwebs-cache import-wp-rocket` تنظیمات (آدرس‌ها و کوکی‌های مستثنا، پارامترها، موبایل و طول عمر کش) را منتقل می‌کند؛ خود WP Rocket را غیرفعال نمی‌کند.
- بهینه‌سازی‌های اختیاری (موارد پرریسک به‌طور پیش‌فرض خاموش): defer جاوااسکریپت با API خود وردپرس، lazy-load تصاویر، cart-fragments هوشمند، غیرفعال‌کردن ایموجی، محدودکردن Heartbeat.

### پیش‌بارگذاری با کران سیستم (پیشنهادی برای فروشگاه‌های پربازدید)

با کاربر وب‌سرور / PHP-FPM اجرا شود، **نه با root**:

```cron
* * * * * cd /path/to/wordpress && wp onwebs-cache preload --run --time=55 --quiet >/dev/null 2>&1
```

گزینه‌ی «IP لوپ‌بک» را روی `127.0.0.1` بگذارید تا درخواست‌های بازسازی از CDN عبور نکنند.

### هدر `X-OnWebs-Cache`

`HIT` یعنی وب‌سرور از کش داد، `STALE` یعنی نسخه‌ی قبلی هنگام بازسازی، `MISS` یعنی PHP ساخت و ذخیره کرد، `BYPASS (دلیل)` یعنی ساخته شد ولی ذخیره نشد.

### جایگزینی WP Rocket

1. `wp onwebs-cache import-wp-rocket --dry-run` و بعد بدون `--dry-run`.
2. WP Rocket را غیرفعال کنید، فایل `wp-content/advanced-cache.php` و پوشه‌ی `wp-content/cache/wp-rocket` را حذف کنید و هر include مربوط به `rocket-nginx` را از پیکربندی nginx بردارید.
3. کش آنوبز CSS/JS را کوچک یا ادغام نمی‌کند. برای minify CSS/JS، تأخیر جاوااسکریپت و حذف CSS استفاده‌نشده از **Perfmatters** (یا Autoptimize / Asset CleanUp) استفاده کنید و هرگز دو افزونه‌ی کوچک‌ساز را هم‌زمان روشن نکنید.
