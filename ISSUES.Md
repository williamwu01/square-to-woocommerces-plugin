# Shar Booking — Issue List (v2, full plugin + theme review)

Covers: `shar-booking.php` + `includes/` + `assets/` (plugin), and `shar-hair-salon-main/shar-hair-salon-main/` (theme).
Ordered by fix priority — top items block everything below them from being testable.
Items marked **(NEW)** were found in the second review pass.

Check items off as you fix them: `- [ ]` → `- [x]`

---

## BLOCKER — site is currently down

- [ ] **1. Duplicate class definition crashes every page load**
  `includes/class-admin-settings.php` is a byte-for-byte copy of `includes/class-webhook.php` — it declares `class Shar_Booking_Webhook` again instead of `Shar_Booking_Admin_Settings`.
  `shar-booking.php:29-30` requires both files back to back → PHP fatal: `Cannot declare class Shar_Booking_Webhook, because the name is already in use`. This fires inside a `plugins_loaded` callback on **every single request**, front-end and wp-admin. This is why the whole site is broken right now.
  **Fix:** Rewrite `class-admin-settings.php` as an actual `Shar_Booking_Admin_Settings` class with a real settings page (`add_options_page`/`register_setting`) for `access_token`, `location_id`, `application_id`, `webhook_secret`, `environment`. There is currently **no UI anywhere** to enter these — grep for `add_menu_page|add_options_page|register_setting` returns nothing in the whole plugin.

---

## CRITICAL — money / security

- [ ] **2. Every booking attempt fatals after the customer is already charged**
  `includes/class-square-api.php:127` — `create_booking()` calls `$this->get_variation_version($svc['variation_id'])`, a method that is **never defined anywhere** in the codebase. The JS never sends `variation_version` (`assets/booking.js:561-568`), so this fires on 100% of bookings. It's caught by `charge_and_book()`'s try/catch (`class-rest-endpoints.php:133`) so it doesn't WSOD — it returns a 500 **after** the card has already been charged (see #3).
  **Fix:** Implement it — resolve the variation's current version via a `retrieveCatalogObject` call server-side, don't rely on client input.

- [ ] **3. Payment is captured before the booking exists, with no rollback — risk of double/triple charges**
  `includes/class-rest-endpoints.php`, `charge_and_book_inner()`: charge card (`:178`) → create WC order (`:189`) → create Square booking (`:219`, always fails per #2) → error caught → UI re-enables "Pay & Confirm" with a **fresh idempotency key** on every retry (`:171` via `wp_generate_uuid4()`). A customer who retries after the error is charged again each time, with zero bookings created. No refund path exists anywhere in the plugin. Related: if `wc_create_order()` returns `WP_Error`, `:196` fatals mid-flow — money taken, no order, no email, no trace.
  **Fix:** Create/validate the booking (or at least confirm slot + resolve variation_version) *before* calling `createPayment`, or add automatic refund-on-failure with a deterministic idempotency key.

- [ ] **4. Unauthenticated price/duration/time tampering on `/charge-and-book`**
  `includes/class-rest-endpoints.php:41-45` — route is fully public (`permission_callback => '__return_true'`), no nonce anywhere in the plugin. `:158-163` computes the Square charge amount purely from client-submitted `price` in the JSON body, never checked against the real `_booking_price` postmeta or Square catalog. `duration` and `start_at` are equally unchecked. Confirmed exploitable end-to-end: `front-page.php:98` / `page-services.php:129` render the real price into a `data-service-price` attribute, the JS basket reads it (`booking.js:72`), and it's replayed straight back to the server. Anyone can call the endpoint directly (app ID / location ID are public via `wp_localize_script`) and pay $0.01 for a real appointment, or book an arbitrary/past timestamp. Also functions as an unthrottled card-testing oracle.
  **Fix:** In `charge_and_book_inner()`, re-look-up each `variation_id`'s authoritative price/duration server-side (from `_booking_price`/`_booking_duration` postmeta or the Square catalog) and ignore the client-submitted values. Re-validate `start_at` against `get_availability()`.

- [ ] **5. `AppointmentSegment` built with fields that are actually read-only in Square's API**
  `includes/class-square-api.php:112-122` — when no specific team member is chosen, an empty string is passed into the constructor and `setAnyTeamMember(true)` is called to mean "any staff," but `any_team_member` is a server-computed, read-only field — Square will reject this with `INVALID_VALUE`. `setDurationMinutes()` (`:115`) is also read-only on this model and silently ignored by Square either way. Also double-check the constructor arg count/order against whatever Square PHP SDK version ships inside the currently-installed WooCommerce Square plugin — this is SDK-version-dependent and worth a quick manual test.
  **Fix:** Resolve a bookable team member server-side (via `searchAvailability` or `listTeamMemberBookingProfiles`) instead of requesting "any."

---

## HIGH

- [ ] **6. (NEW) Every HTML page is sent with a 1-year immutable browser cache header**
  `functions.php:304-310` (`shar_long_cache_headers` on the `wp_headers` filter) — the comment says "for static assets," but `wp_headers` **never fires for static assets** (the web server serves those directly, bypassing PHP). It fires for WordPress-rendered HTML pages. So every front-end page — homepage, services page, cart, checkout — is sent `Cache-Control: public, max-age=31536000, immutable`. Browsers and CDNs will serve **stale HTML for up to a year**: content updates invisible to returning visitors, stale nonces breaking WooCommerce checkout, and `public` invites shared proxies to cache personalized pages. This can also masquerade as "my changes aren't showing up" during development.
  **Fix:** Delete this filter entirely. Long-cache static assets at the web-server level (or via a caching plugin), never on HTML responses.

- [ ] **7. Staff-taxonomy code references taxonomies that are never registered — one path fatals, two features are dead**
  Three different staff-taxonomy names are used across the theme and **none of them is ever registered** (only `shar-testimonial-taxonomy` and `shar-service-category` are registered in `inc/cpt-taxonomy.php:200-246`):
  - `shar-staff-taxonomy` in the save/update sync (`inc/cpt-taxonomy.php:248-308`): `get_term_by()` against an invalid taxonomy always returns `false`; when a staff post is **trashed** (`:283-286`), `$term_id = $term->term_id;` runs with no null check → **fatal `Attempt to read property "term_id" on bool` every time anyone trashes a staff member**.
  - `shar-staff-taxonomy` again in `single-shar-staff.php:47-54` — the tax_query against an invalid taxonomy returns nothing, so the "Services:" section on every staff profile is **always empty**. (Same file also calls `wp_reset_postdata()` *inside* the inner loop at `:69` — harmless but wrong.)
  - `shar-staff-type` (a third spelling) in `archive-shar-staff.php:53` — guarded by `is_wp_error()`, so it just silently never shows categories.
  **Fix:** Register the taxonomy once under one name and use it consistently, or delete all three references — the feature has never worked.

- [ ] **8. Team-member assignment zips by array index with an unsafe fallback**
  `assets/booking.js:567` — `team_member_id: (selectedSlot.team_member_ids || [])[idx] || (selectedSlot.team_member_ids || [])[0] || ''`. If Square returns fewer/null team member IDs than services in the basket (common — segments can come back with a null team member), the unmatched service silently gets team member #0 instead of erroring, which can either fail booking creation or assign the wrong stylist to a service they're not set up for.
  **Fix:** Have the server return `{variation_id, team_member_id}` pairs instead of a bare array the client zips by position.

- [ ] **9. `array_filter()` on the service-ID list breaks JSON array serialization to Square**
  `includes/class-square-api.php:57`, `class-rest-endpoints.php:59,110` — `array_filter(array_map(...))` preserves original array keys. A comma list with an empty segment (`"idA,,idB"` or a trailing comma) produces non-contiguous keys (`[0=>'idA', 2=>'idB']`), which the SDK serializes as a JSON *object* instead of an array — Square rejects the request.
  **Fix:** Wrap with `array_values()` after filtering.

---

## MEDIUM

- [ ] **10. Homepage "Book" buttons default every service to 60 minutes**
  `front-page.php:91-99` omits the `data-service-duration` attribute (present and correct in `page-services.php:130`). `booking.js:73` falls back to `60` when missing. Any service actually longer than an hour, booked from the homepage, gets scheduled/treated as 60 min.
  **Fix:** Add `data-service-duration="<?php echo esc_attr( get_post_meta( get_the_ID(), '_booking_duration', true ) ); ?>"` to the button in `front-page.php`.

- [ ] **11. (NEW) Homepage service cards read price/duration from the wrong meta keys — the meta line never renders**
  `front-page.php:66-67` displays price/duration from ACF `get_field('price')` / `get_field('duration')`, but the Square sync writes `_booking_price` / `_booking_duration` (`class-square-api.php:539-540`), and `page-services.php:69-70` correctly reads those. Unless someone manually fills ACF fields named `price`/`duration` on each service, the homepage "Price / Duration" line is always empty. Note the same template's *button* (`:98`) correctly uses `_booking_price` — two different data sources three lines apart.
  **Fix:** Read `_booking_price` / `_booking_duration` for display, same as page-services.php.

- [ ] **12. (NEW) "View All Services" and staff "Book Now" links point to `/service/`, which 404s**
  `front-page.php:125` and `single-shar-staff.php:24` link to `/service/` — that's the `shar-service` CPT rewrite slug, but the CPT is `publicly_queryable => false` with `has_archive => false` (`inc/cpt-taxonomy.php:23,30`), so `/service/` can never resolve. The header link (`front-page.php:53`) correctly uses `/services/` (the real page using the Services template).
  **Fix:** Point both links at `/services/`.

- [ ] **13. Broken permalinks on every homepage service card**
  Same root cause as #12: `front-page.php:83` wraps each service image in `<a href="<?php the_permalink(); ?>">`, but single `shar-service` URLs can never resolve (`publicly_queryable => false`, and no `single-shar-service.php` template exists). Every service image link on the homepage 404s.
  **Fix:** Either make the CPT publicly queryable and add a single template, or remove the link wrapper.

- [ ] **14. Rewrite-slug collision: Staff CPT vs. Testimonial taxonomy**
  `inc/cpt-taxonomy.php:70` registers `shar-staff` with `'rewrite' => array('slug' => 'staff')`. `inc/cpt-taxonomy.php:224` registers the unrelated `shar-testimonial-taxonomy` with the *same* `'rewrite' => array('slug' => 'staff')` — looks like copy-paste. One of the two won't route correctly.
  **Fix:** Give the testimonial taxonomy its own slug (e.g. `testimonial-tag`).

- [ ] **15. (NEW) Theme fatals on the front end if WooCommerce is ever deactivated**
  `functions.php:267-301` — `shar_remove_wc_styles()` / `shar_remove_wc_scripts()` are hooked unconditionally and call `is_woocommerce()`, `is_cart()`, `is_checkout()`, `is_account_page()` — all WooCommerce-only functions. The rest of the theme correctly guards WC code with `class_exists('WooCommerce')` (`functions.php:348`); these two hooks don't. Deactivate WooCommerce for any reason → undefined-function fatal on every front-end page.
  **Fix:** Bail early in both functions with `if ( ! class_exists( 'WooCommerce' ) ) return;`.

- [ ] **16. No pagination on `listCatalog()` calls**
  `includes/class-square-api.php:172` (`list_appointment_services`) and `:318` (`sync_services_to_cpt`) never read the response cursor. Any account with more than one page of catalog objects silently loses services/categories/images past page 1.
  **Fix:** Loop using `getResult()->getCursor()` until null.

- [ ] **17. Only the first variation of each Square item gets synced to a post**
  `includes/class-square-api.php:419-428` — the loop over `$variations` `break`s after the first, so `_square_service_variation_id` / `_booking_price` / `_booking_duration` only ever reflect variation #1. Any service with multiple variations (e.g. short/long hair pricing) is only bookable at one price/duration. (Contrast with `list_appointment_services()`, `:198-227`, which correctly emits one row per variation — the two functions disagree about the data model.)
  **Fix:** Decide whether the CPT should represent one post per item or one post per variation, and make both functions consistent.

- [ ] **18. Webhook signature check uses the wrong URL, likely causing every webhook to 401**
  `includes/class-webhook.php:34` builds the HMAC base string from `rest_url('shar/v1/webhook')`, but Square signs the request using the **exact notification URL configured in the Square dashboard** — any mismatch (plain permalinks, proxy/https quirks, www vs. apex, trailing slash) makes `hash_equals` fail at `:39`, silently killing catalog auto-sync (its only trigger, `:55`).
  **Fix:** Store the literal notification URL in settings and compare against that instead of regenerating it.

- [ ] **19. Webhook does a synchronous full catalog + image sync inline, with no replay protection**
  `includes/class-webhook.php:75-91` — `sync_catalog()` runs `listCatalog` plus N× `media_sideload_image()` synchronously inside the webhook request. Square's retry timeout is short; large catalogs will time out, Square retries, and each retry restarts a full sync, racing itself. No timestamp/nonce check means a captured valid request could be replayed indefinitely.
  **Fix:** Enqueue via `wp_schedule_single_event` and return 200 immediately.

- [ ] **20. Timezone inconsistency between confirmation email and order admin view**
  `includes/class-rest-endpoints.php:264` uses `get_option('timezone_string') ?: 'UTC'` — empty on sites configured with a UTC *offset* instead of a named city, silently showing the wrong appointment time in the customer's confirmation email. Separately, `includes/class-wc-hooks.php:47` does `new DateTime($start_at)` with **no timezone conversion at all** in the order meta box, so admin and customer can see different times for the same appointment. (The rest of the plugin correctly uses `wp_timezone_string()`, e.g. `class-square-api.php:40`.)
  **Fix:** Use `wp_timezone_string()` consistently everywhere a stored UTC instant is displayed.

- [ ] **21. `cal_days_in_month()` requires the PHP `calendar` extension, and isn't guarded**
  `includes/class-rest-endpoints.php:67`, inside `get_month_availability()` with no try/catch — if the extension isn't installed, the route 500s. `booking.js:297-303` swallows the failure silently, so the whole calendar just renders every date greyed out with no visible error.
  **Fix:** Replace with `(int) date('t', mktime(0,0,0,$month,1,$year))` (no extension needed), or wrap in try/catch either way.

- [ ] **22. Admin-menu-hiding code silently never runs**
  `functions.php:217-245` — `fwd_remove_admin_links()` and `fwd_remove_menu_pages()` (including a hardcoded `user_ID == 5` check meant to strip Plugins/Users/Settings/Tools from the admin menu) are declared and hooked to `admin_menu`/`admin_init` from *inside* `shar_salon_scripts()`, which only runs via `wp_enqueue_scripts` — a front-end-only hook. It never fires in wp-admin, so these hooks are never registered. Note separately that `remove_menu_page()` only hides a UI link, it doesn't revoke the capability — even fixed, a direct URL to `/wp-admin/plugins.php` would still work for that user. (Same structural smell: `is_single_shar_service()` is also declared inside `shar_salon_scripts()` — works, but any second invocation of the parent function would fatal with a redeclaration error.)
  **Fix:** If this restriction is still wanted, move the two `add_action()` calls to top-level code, and pair it with real role/capability changes rather than just hiding menu items.

---

## LOW

- [ ] **23. (NEW) `top-feature.js` throws a TypeError on every page — scroll-to-top has never worked**
  `js/top-feature.js:3-5` does `document.querySelector('#scroll-top').addEventListener(...)`, but **no template anywhere renders an element with id `scroll-top`** (grep: only the CSS class `.scroll-top` in `css/top-feature.css` and this querySelector). The script is enqueued unconditionally on every page (`functions.php:247`), so every page logs `Cannot read properties of null (reading 'addEventListener')` and the feature silently doesn't exist.
  **Fix:** Either render the button in `footer.php` or remove the script+style enqueue.

- [ ] **24. (NEW) Swiper is enqueued on pages that contain no Swiper markup**
  `functions.php:210-213` loads `swiper-bundle` (CSS+JS, ~140KB) plus `js/swiper-settings.js` on the front page and single-service pages, but no template in the theme outputs `.swiper` or `.swiper-home` markup (the homepage hero/reviews are custom inline-JS carousels, and single-service pages can't render at all per #13). Dead payload on the most visited page.
  **Fix:** Remove the enqueues (and `swiper-settings.js`) or the whole swiper bundle from the theme.

- [ ] **25. (NEW) Footer fetches contact info theme mods and never displays them**
  `footer.php:8-10` pulls `shar_contact_address`, `shar_contact_phone`, `shar_contact_email` — set up with a full Customizer UI (`inc/customizer.php:68-95`) — but the footer only ever outputs the social links and hours. Anything the client types into Customize → Contact Info for address/phone/email is silently never shown. Likely an unfinished footer column.
  **Fix:** Render them (there are even ready-made icons, see #29) or drop the dead vars + customizer fields.

- [ ] **26. Internal exception messages leak to anonymous clients**
  `includes/class-rest-endpoints.php:135` — `'Server error: ' . $e->getMessage()` is returned verbatim and displayed by `booking.js:603`. Currently leaks the exact undefined-method error from #2; other exceptions could leak file paths.
  **Fix:** Log the detail server-side, return a generic message to the client.

- [ ] **27. Dead `/nonce` REST route**
  `includes/class-rest-endpoints.php:12-18` — nothing in `assets/booking.js` ever calls it (only a comment explaining why nonces are intentionally *not* used). Safe to delete.

- [ ] **28. Order admin meta box shows raw Square variation IDs instead of service names**
  `includes/class-rest-endpoints.php:203-209` strips the `name` field before storing `_shar_booking_services` on the order. `includes/class-wc-hooks.php:41-44` then has no `name` to show, so admins see raw IDs like `PXH7NLQ3CJ...` in the "Services" line. There's also a dead `$names` variable at `:42` that's computed and never used.
  **Fix:** Store `name` alongside `variation_id`/`team_member_id`/`duration` in the order meta, and use it in the meta box.

- [ ] **29. (NEW) Dead SVG-in-PHP files in the theme images folder**
  `images/address.php`, `images/insta.php`, `images/mail.php`, `images/phone.php` contain raw inline SVG markup saved with a `.php` extension, and nothing in the theme ever includes them. Harmless but confusing (and directly requestable as "PHP" URLs). Related to the unfinished footer contact column (#25).
  **Fix:** Use them in the footer, or delete them (rename to `.svg` if kept).

- [ ] **30. `new DateTime($start_at)` unguarded in the order meta box**
  `includes/class-wc-hooks.php:47` — `_shar_booking_start_at` comes from client input sanitized only with `sanitize_text_field` (`class-rest-endpoints.php:143`). A malformed value throws inside an admin render context with no try/catch, fatalling the order-edit screen for that specific order.

- [ ] **31. Calendar's "today" check compares UTC date to a locally-built date string**
  `assets/booking.js:322` — `new Date().toISOString().split('T')[0]` is always the UTC date, compared against `dateStr` values built from local year/month/day (`:332-334`). For users behind UTC in the evening, `todayStr` has already rolled to tomorrow, so today's remaining slots become unreachable.

- [ ] **32. Plugin header version doesn't match enqueued asset versions**
  `shar-booking.php:5` says `Version: 1.0.0`; enqueue calls use `'1.0.4'` as the cache-busting version for CSS/JS (`:53-54`). Harmless, but confusing when debugging cache issues.

---

## Confirmed NOT bugs (checked and ruled out)

- XSS handling is correct throughout — `esc()` in `booking.js:94` covers both `innerHTML` sinks, error paths use `textContent`, PHP output uses `esc_html()`/`esc_attr()`/`esc_url()` consistently in both plugin and theme templates. The portfolio lightbox injects URLs into `innerHTML`, but they pass through `esc_url_raw` on save and are admin-controlled — acceptable.
- `hash_equals()` in `class-webhook.php:39` is used correctly (constant-time, correct argument order) — only the *input* to the HMAC (issue #18) is wrong, not the comparison itself.
- No SQL injection surface anywhere (no raw `$wpdb` usage in plugin or theme).
- Access token is correctly kept server-side and never passed to `wp_localize_script`.
- `shar-service` / `shar-service-category` registration itself (`inc/cpt-taxonomy.php`) is fine — it was wrongly flagged as missing in an earlier pass before the theme folder was visible.
- `the_title()`/`the_content()` called outside a formal loop in `page-contact-us.php` / `page-portfolio.php` works fine on singular templates (WP 5.2+).
- `page-about.php` block parsing, the portfolio lazy-load/lightbox JS, and the customizer business-hours output are all sound.