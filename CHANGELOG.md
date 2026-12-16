# Changelog

## 1.1.0

### Added
- **nginx support**: `wp onwebs-cache nginx [--part=http|server|all] [--strict-args] [--test]` prints a snippet that mirrors the plugin's rules (method, query string, cookies, excluded URIs, rebuild header, optional mobile variant, `X-OnWebs-Cache: HIT/STALE`). Settings page "Server" section with the snippet and a test button.
- **Cached pages for visitors with a WooCommerce cart** (`cache_cart_visitors`, on by default, like WP Rocket). Pages built for them are never stored.
- **Stale-while-rebuild**: purged pages are kept as `index-stale.html` (max `stale_max_minutes`, default 10) and rebuilt immediately after the response is sent (`rebuild_now`, `rebuild_now_max`). Option `stale_on_purge_all`.
- **Precompressed `index.html.gz`** (`gzip_files`) for nginx `gzip_static` and Apache.
- **Prioritised queue** (purged → purged pagination → missing → refresh) with MySQL named locks.
- `wp onwebs-cache preload --run [--max] [--time] [--ignore-visitors]` for a system timer; WP-Cron steps back while it is active.
- URL discovery from Rank Math / Yoast / core sitemaps (`sitemap_preload`) and category/shop pagination (`preload_term_pages`).
- `refresh_hours` (default 20): old pages are re-rendered in place, never deleted.
- `exclude_regex`, `mobile_separate`, `loopback_ip`, `purge_listings_on_qty` options.
- Purging on scheduled sales (`wc_after_products_starting_sales` / `ending_sales`) and direct `_price`, `_sale_price`, `_regular_price`, `_stock`, `_stock_status` meta writes.
- `wp onwebs-cache import-wp-rocket [--dry-run]` and an admin button.
- `wp onwebs-cache stale-cleanup`, `wp onwebs-cache purge --all-stale`; `status` shows server type, nginx test, stale count and queue per bucket.
- Filters: `onwebs_cache_bypass_cookies`, `onwebs_cache_excluded_uri_regex`, `onwebs_cache_mobile_regex`, `onwebs_cache_allowed_set_cookies`, `onwebs_cache_allowed_hosts`, `onwebs_cache_sitemap_urls`, `onwebs_cache_stale_max_age`, `onwebs_cache_preload_hard_load`, `onwebs_cache_preload_pause_ms`, `onwebs_cache_loopback_sslverify`; action `onwebs_cache_purged_url`.
- Upgrade routine (runs once per version): migrates the old default cookie list and queue, rewrites `.htaccess` and the cache-folder rules.
- Self-contained logic tests: `php tests/run-tests.php`.

### Fixed (review of the nginx / stale / preload work)
- A page purged again while only its stale copy existed was not rebuilt immediately; builds discarded by a newer purge are now rebuilt right after the request.
- A purge landing between the purge check and the final rename of a build could leave pre-purge HTML marked as fresh; the check runs again after the rename. Builds of `/page/N/` folders that did not exist yet also honour the listing's purge.
- Unpublished, trashed, deleted or renamed posts/products: the page at the old URL is deleted (it used to stay cached, or be served stale for minutes). Rebuilds that get 404/410/301/308 from WordPress delete the cached copies.
- Pages requested with tracking parameters are served from cache but no longer stored (WordPress copies the query string into pagination links and the ordering form). Requests with `woocommerce_recently_viewed` are no longer stored.
- Listings a product was removed from are purged (`set_object_terms`), and product pages that list it as an upsell.
- Automatic purge-alls (updates, plugin activation, WooCommerce/theme settings, Elementor) keep pages as stale copies; the button keeps the old behaviour.
- Stale registry: autoload off, one write per purge-all, updates under the queue lock with a fresh read; the shutdown sweep only runs while a flag file exists.
- Queue: no read-modify-write without the lock (retried, then deferred to shutdown); the preloader claims one entry at a time and puts it back after a fatal error.
- Preload pacing: purged pagination is not held back by visitors; never-cached/refresh pages get one build per run even on a busy shop; purged pages are paced after the first *Pages rebuilt immediately* of a run.
- Cache folder ownership: folders and markers created by WP-CLI as root are handed to the cache folder's owner; `status` and the settings page report an unwritable cache folder; the preloader counts "built but not stored".
- `.htaccess`: the `.html.gz` rule sets `Content-Encoding: gzip` in the root block too (does not rely on the cache folder's own `.htaccess`).
- Without `fastcgi_finish_request` the fire-and-forget rebuilds delay the response by at most 2 x 0.1 s.
- nginx variables carry a per-site suffix, so several sites can share one nginx.
- WP Rocket import: reject URIs decoded and anchored like WP Rocket; lifespan only with `--with-lifespan`; separate mobile cache only when WP Rocket cached mobile with separate files; `--query-strings-as-ignored`; excluded pages purged after import; nginx reminder. `exclude_paths` / `exclude_regex` are decoded on save.
- Sitemaps: child sitemaps on other hosts are skipped and the whole read has a time budget.

### Changed
- One source of truth for cookies, URIs, parameters and mobile detection (`OnWebs_Cache_Rules`), used by PHP, `.htaccess` and nginx.
- `.htaccess` rules: GET and HEAD, rebuild-header check, built-in URI exclusions, `.gz` and stale rules.
- `ttl_hours` default 0 (never expire; 0 is now allowed). A lifespan re-renders pages in place instead of deleting them.
- New installs: `defer_js`, `lazy_images` and `cart_fragments` default off. Smart cart fragments do nothing while cart visitors are cached.
- Saving settings purges the cache only when a setting that changes the HTML was modified.
- Order stock reduction refreshes only the product page (listings follow on stock-status or price changes, or always with `purge_listings_on_qty`).
- Preload thresholds: busy build time 8 s (was 4 s).
- Author header credits ویرا وب آریا (OnWebs).

### Fixed
- B1: skipped (already cached) queue entries counted toward the per-run limit.
- B2: CLI preload spun in a busy loop and deleted the runner lock (double runners).
- B3: queue read-modify-write races and full-queue rewrites after every URL.
- B4: a build started before a purge could store the old price/stock.
- B5: recursive purge deleted whole subtrees (all products under `/shop/`, sub-categories) and never re-queued them.
- B6: every order purged every listing of the product.
- B7: arbitrary `Host` headers created cache trees.
- B8: translation updates purged everything.
- B9: admin heartbeat, AJAX and preload requests counted as visitor activity.
- B10: smart cart fragments removed the fragments script from pages served to cart visitors.
- B11: bypass cookies were matched against cookie values in PHP.
- B12: `ref` affiliate parameter documented (remove it from ignored parameters if an affiliate plugin uses it).
- B13: lifespan could not be 0 and expiry created misses.
- B14: deleting a term did not purge its archive.
- B15: pending/spam reviews purged the product page.
- B16: preload could not bypass a CDN (new loopback IP).
- B17: misleading ".htaccess missing" notice on nginx.
- B18: purge, deactivation and uninstall now remove `.gz` and stale files.
- B19: no upgrade routine (rules were refreshed only on activation/save).
- B20: misplaced docblock, `.activity` left after uninstall, unsafe nginx hint in the README.

## 1.0.0

- First release: static HTML page cache served through `.htaccess`, WooCommerce-aware purging, WP-Cron preloading, safe front-end optimisations, admin bar buttons, WP-CLI, Persian translation.
