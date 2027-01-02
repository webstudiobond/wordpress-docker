# Angie Custom Configuration Directory (`conf.d`)

Place optional site-specific Angie configuration snippets here.
Snippets are mounted inside the `angie` container at `/etc/angie/conf.d/` as read-only.
Each snippet has a corresponding `.example` template that can be copied or renamed to `.conf`.

Baseline security headers (`X-Frame-Options`, `X-Content-Type-Options`, `X-XSS-Protection`, `Referrer-Policy`, `Permissions-Policy`, `Cross-Origin-Resource-Policy`, `Cross-Origin-Opener-Policy`, `Cross-Origin-Embedder-Policy`, `X-Download-Options`, `X-Permitted-Cross-Domain-Policies`) and HSTS (`Strict-Transport-Security`) are added by Edge Angie to every response, which also strips any upstream copies sent by this container. The internal Angie container sets only content-dependent headers such as `Content-Security-Policy` and `Cache-Control`; do not add baseline headers to local snippets, as Edge Angie removes them before they reach the client.

### `http` Context:
- `limit_zones.conf` (`limit_zones.conf.example`) — Rate-limiting zone definitions (pairs with `limit_all.conf`)
- `nginx-map.conf` (`nginx-map.conf.example`) — Custom site-specific maps (high-performance SEO redirects, rate-limit whitelisting, dynamic CORS)
- `wp-cron-allowlist.conf` (`wp-cron-allowlist.conf.example`) — IP allowlist map for `wp-cron.php` (pairs with `wp-cron-access.conf`)
- `firewall-7g.conf` (`firewall-7g.conf.example`) — Official 7G WAF rule maps for query strings, request URIs, and bad user agents (pairs with `firewall-7g-rules.conf`)

### `server` Context (Top):
- `allow-deny-access.conf` (`allow-deny-access.conf.example`) — IP access control (allowlist/denylist based on the trusted real client IP)
- `blockbots.conf` (`blockbots.conf.example`) — Bad bot blocking by `User-Agent`; included ahead of `wphide-nginx.conf` and `rocket-nginx.conf` so rewritten paths and cached pages are checked as well
- `wp-cron-access.conf` (`wp-cron-access.conf.example`) — Returns 404 for `wp-cron.php` requests from any IP address not listed in `wp-cron-allowlist.conf`; included ahead of `wphide-nginx.conf` and `rocket-nginx.conf`
- `firewall-7g-rules.conf` (`firewall-7g-rules.conf.example`) — Evaluates the 7G WAF maps and rejects matching requests with 403; enable together with `firewall-7g.conf` only on sites that do not run WP Hide
- `wphide-nginx.conf` — WP Hide firewall and path rewriting rules (loaded from `/var/www/html/wphide-nginx.conf`; mutually exclusive with `firewall-7g-rules.conf`)
- `rocket-nginx.conf` (`rocket-nginx.conf.example`) — SatelliteWP WP Rocket static cache integration (alongside `rocket-nginx/` snippets)
  - `rocket-nginx/global.debug.conf` (`global.debug.conf.example`) — Restricts the `X-Rocket-Nginx-*` debug headers to trusted administrator IPs and strips them from static assets; loaded automatically by `rocket-nginx.conf`

### `location /` Context:
- `limit_all.conf` (`limit_all.conf.example`) — Rate-limiting enforcement (pairs with `limit_zones.conf`); throttled requests receive the custom anonymous 429 error page from `angie.conf` and remain distinguishable as 429 in Edge access logs
- `cache.conf` (`cache.conf.example`) — Static caching headers / rules

### `location ~ [^/]\.php(/|$)` Context:
- `fastcgi_cache.conf` (or `nginx.fastcgi_cache.conf`) — FastCGI microcaching directives
- `csp-dynamic-php.conf` (`csp-dynamic-php.conf.example`) — Specialized CSP rules for dynamic/authenticated PHP output (admin, logged-in sessions, checkout)

### `server` Context (Bottom):
- `prefetch-proxy.conf` (`prefetch-proxy.conf.example`) — Disallow Chrome prefetch-proxy crawler
- `redirect.conf` (`redirect.conf.example`) — Custom site SEO redirects
- `wordfence.conf` (`wordfence.conf.example`) — Wordfence WAF `.user.ini` protection
*(Note: W3 Total Cache rules are read directly from WordPress root at `/var/www/html/nginx[.]conf`)*

---

### Interdependent Snippet Pairs:
- **`limit_zones.conf` & `limit_all.conf`**: `limit_zones.conf` allocates rate-limiting shared-memory zones in `http`, which are enforced by `limit_all.conf` inside `location /`.
- **`wp-cron-allowlist.conf` & `wp-cron-access.conf`**: The first defines the `$wp_cron_denied` map in `http`, while the second enforces it in the `server` block; enabling `wp-cron-access.conf` without `wp-cron-allowlist.conf` causes Angie to fail on startup with an unknown-variable error.
- **`firewall-7g.conf` & `firewall-7g-rules.conf`**: The first defines the `$*_7g` maps in `http`, while the second rejects matching requests in the `server` block; enabling `firewall-7g-rules.conf` without `firewall-7g.conf` causes Angie to fail on startup with an unknown-variable error. Use this pair only on sites without WP Hide. WP Hide generates and manages its own complete 7G ruleset under the same variable names (`wphide-firewall-nginx.conf` and `wphide-nginx.conf`) across plugin updates, so never enable this pair alongside WP Hide — loading both map files simultaneously causes Angie to fail on startup with a duplicate-variable error.

> **Note**: Angie uses glob syntax `[.]conf` for these includes, so if any file is omitted, Angie starts normally without errors.
