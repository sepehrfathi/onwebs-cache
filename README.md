# OnWebs Cache

Fast, dependency-free **static page cache for WordPress and WooCommerce**.

Pages are written to disk as plain HTML and served by the web server straight from `.htaccess` rewrite rules — no PHP, no database, no drop-in. Works on Apache, LiteSpeed / OpenLiteSpeed and any host that reads `.htaccess`.

[فارسی](#فارسی)

## Features

- **Static HTML cache served without PHP** — a cached page costs the server about as much as an image.
- **WooCommerce-aware** — never caches cart, checkout, account, search, notices or visitors with a cart/session/login cookie. Out-of-stock and price changes (including stock reduced by orders) purge the right pages automatically.
- **Smart purging** — editing a post purges the post, the home page, the shop/blog page, every category it belongs to (with parents and pagination) and its author page. Templates, menus, widgets, Customizer, Elementor CSS regeneration and plugin updates purge everything.
- **Preloading** — a background crawler (WP-Cron, gentle on shared hosting) warms every product, page, post and category, re-warms pages right after they are purged, and refreshes expired ones, so visitors almost never wait for a page to be built.
- **Ignored tracking parameters** — `utm_*`, `gclid`, `fbclid`, `srsltid`, … are still served from cache.
- **Safe front-end optimisations**
  - Defer JavaScript through the core *script loading strategy* API (WordPress only defers where it is safe).
  - Lazy-load images and iframes, keeping the first images eager.
  - Smart WooCommerce cart fragments: skip the uncached `?wc-ajax=get_refreshed_fragments` request while the cart is empty (kept when another script, such as a custom mini-cart, depends on it).
  - Disable emoji script, limit Heartbeat, optional jQuery Migrate removal and HTML minification.
  - Long browser-cache headers for static files and gzip for text.
- **Admin bar** buttons: purge all, purge this page, preload. Status page with cache size and preload queue.
- **WP-CLI**: `wp onwebs-cache purge|preload|status|rules`.
- Clean uninstall: rules, files, options and cron events are removed.
- Persian (fa_IR) translation included.

## How it works

```
Visitor ──► .htaccess ──(cached file exists, no login/cart cookie)──► /wp-content/cache/onwebs-cache/<host>/<path>/index.html
                │
                └──(otherwise)──► WordPress ──► page is built ──► stored for the next visitor
```

Cached responses carry `X-OnWebs-Cache: HIT`. Pages built by PHP carry `X-OnWebs-Cache: MISS` or `BYPASS (<reason>)`, which makes debugging easy:

```bash
curl -sI https://example.com/ | grep -i x-onwebs-cache
```

## Installation

1. Download the [latest release](../../releases) or clone this repository into `wp-content/plugins/onwebs-cache`.
2. Deactivate any other page-cache plugin.
3. Activate **OnWebs Cache**. The `.htaccess` rules are added and preloading starts.
4. Optional: **Settings → OnWebs Cache**.

> WP-Cron drives preloading. On sites where most traffic is served from cache, add a real cron job so WP-Cron keeps running:
> `*/5 * * * * wget -q -O - https://example.com/wp-cron.php?doing_wp_cron >/dev/null 2>&1`

## Hooks

| Hook | Type | Use |
|---|---|---|
| `onwebs_cache_skip_reason` | filter | Return a non-empty string to keep the current page out of the cache. |
| `onwebs_cache_html` | filter | Change the final HTML before it is sent and stored. |
| `onwebs_cache_preload_limit` | filter | Maximum URLs the preloader collects (default 3000). |
| `onwebs_cache_purge_all` | action | Purge everything. |
| `onwebs_cache_purge_url` | action | Purge one URL. |
| `onwebs_cache_purge_post` | action | Purge a post and every listing that shows it. |
| `onwebs_cache_purged_all` | action | Fired after a full purge. |

Defining `DONOTCACHEPAGE` (as many plugins do) also keeps a page out of the cache.

## Requirements

WordPress 6.3+, PHP 7.4+, a web server that honours `.htaccess` with `mod_rewrite` (Apache, LiteSpeed, OpenLiteSpeed). On Nginx, point `try_files` at `/wp-content/cache/onwebs-cache/$host${uri}index.html` before `/index.php`.

## License

GPL-2.0-or-later.

---

## فارسی

**کش آنوبز** یک افزونه‌ی کش صفحه‌ی سبک و سریع برای وردپرس و ووکامرس است. هر صفحه یک بار ساخته می‌شود و به‌صورت فایل HTML روی دیسک ذخیره می‌شود. از آن به بعد، وب‌سرور همان فایل را مستقیم از طریق `.htaccess` و بدون اجرای PHP و دیتابیس به بازدیدکننده می‌دهد.

- سبد خرید، تسویه حساب، حساب کاربری، جستجو و کاربرانی که وارد شده‌اند یا چیزی در سبد خرید دارند هیچ‌وقت کش نمی‌شوند.
- وقتی محصولی ویرایش یا ناموجود می‌شود یا سفارشی ثبت می‌شود، فقط صفحه‌های مرتبط (محصول، دسته‌ها، فروشگاه و صفحه‌ی اصلی) پاک می‌شوند و فوراً دوباره ساخته می‌شوند.
- همه‌ی صفحه‌ها در پس‌زمینه از قبل ساخته می‌شوند تا هیچ بازدیدکننده‌ای منتظر ساخت صفحه نماند.
- بهینه‌سازی‌های امن: defer جاوااسکریپت با API خود وردپرس، بارگذاری تنبل (lazy-load) تصاویر، حذف درخواست cart-fragments وقتی سبد خالی است، و کش مرورگر.
- دکمه‌های نوار مدیریت، صفحه‌ی تنظیمات فارسی و دستورهای WP-CLI.
