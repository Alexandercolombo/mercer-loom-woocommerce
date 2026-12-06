# Mercer & Loom: WooCommerce HPOS Storefront & Trade-Spec Configurator Specimen

> **Honest Concept Specimen Notice:** Mercer & Loom is a fictional architectural lighting and cast-brass hardware studio created by Alexander Colombo as a technical portfolio specimen. It demonstrates staging-first WooCommerce HPOS engineering, custom PHP 8.1+ cart and order metadata architecture, and accessible editorial storefront design. No live store, customer accounts, or payment processing exist in this repository.

## What Is Included

1. **Installable WooCommerce HPOS Extension (`woocommerce-plugin/mercer-loom-spec-cart/mercer-loom-spec-cart.php`)**
   - Strict PHP 8.1+ (`declare(strict_types=1);`), WordPress 6.6+ header (`Requires at least: 6.6`, `Requires Plugins: woocommerce`), and direct-access `ABSPATH` guard.
   - Declares native WooCommerce High-Performance Order Storage compatibility via `Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true)`.
   - Uses a shared product eligibility helper (`is_configurable_product()`) across rendering, archive AJAX quick-add guards, validation, cart capture, and WooCommerce "Order again" (`woocommerce_order_again_cart_item_data`).
   - Registers custom product meta (`_ml_spec_enabled`, `_ml_lead_weeks_base`, `_ml_default_finish`, `_ml_default_voltage`) with `sanitize_callback` and `auth_callback`, honoring saved defaults in the form and variation-to-parent lead-time resolution.
   - Validates and sanitizes product specifications (hardware finish, `120V UL` / `240V CE` voltage assembly, `ELV / Triac` / `0-10V Commercial` dimming protocol) against server-side allowlists with `wp_verify_nonce`, producing a server-generated spec SKU.
   - Persists custom configuration attributes and raw option keys through `woocommerce_add_cart_item_data`, `woocommerce_get_item_data`, and `woocommerce_checkout_create_order_line_item`, syncing trade summaries on both Classic Checkout (`woocommerce_checkout_create_order`) and Block Checkout (`woocommerce_store_api_checkout_update_order_meta`) via `$order->update_meta_data()` and `$order->delete_meta_data()`.
   - Computes re-entry safe pricing (capturing the active catalog/sale price on `_ml_base_price` before the first `set_price()`), quantity-based trade discounts (10% off 4 to 7 fixtures, 15% off 8+ fixtures), and destination-derived zone freight fees using `$cart->get_cart_contents_total()` for the `$6,500` net waiver.
   - Exposes a nonce-gated REST endpoint (`POST /wp-json/mercer-loom/v1/freight-estimate`) with native WP REST JSON Schema validation (`integer` bounds and `enum` zone matching).

2. **Locked Block Theme Configuration (`woocommerce-plugin/mercer-loom-spec-cart/theme/theme.json`)**
   - WordPress `theme.json` Schema v3 with `defaultFontSizes: false`, `defaultSpacingSizes: false`, `color.custom: false`, and `color.customGradient: false`.
   - Enforces the Mercer & Loom architectural palette (`#F4F1EA` Warm Putty, `#FCFBF8` Warm Linen, `#1D1C1A` Espresso Brass Ink, `#59534A` Weathered Bronze, `#7A511D` Burnished Ochre Ink).

3. **Interactive Static Storefront & Cart Preview (`preview/index.html`)**
   - Self-contained storefront configurator for the Sutton Fluted Alabaster Sconce (`ML-SC-04`) with live SKU, unit pricing, and lead-time updates.
   - Accessible slide-out specification bag drawer (`role="dialog"`, `aria-modal="true"`, `inert` background, `Escape` and `Tab` focus management) with live trade-tier discount calculation and crated freight estimator.
   - Secondary architecture tab inspecting the PHP 8.1+ HPOS hooks, data-flow diagram, and compliance verification matrix.

4. **Upwork Portfolio Gallery Slides (`slides/slide-1.html` through `slides/slide-3.html`)**
   - Three fixed `1600x1200` editorial slides rendered into `dist/slide-1.png`, `dist/slide-2.png`, and `dist/slide-3.png`, alongside desktop (`dist/preview-1440.png`) and 390px mobile (`dist/preview-390.png`) captures.

## Installation Notes (Staging WordPress 6.6+ & WooCommerce 8.5+)

1. Copy `woocommerce-plugin/mercer-loom-spec-cart/` into `wp-content/plugins/mercer-loom-spec-cart/`.
2. Confirm PHP 8.1+ and WooCommerce 8.5+ with High-Performance Order Storage enabled under **WooCommerce > Settings > Advanced > Features**.
3. Activate **Mercer & Loom Trade-Spec Cart & HPOS Freight** in WordPress Admin.
4. Optionally merge `theme/theme.json` into your child block theme root to enforce the locked color, spacing, and typography tokens.

## Automated Verification

Run the zero-dependency verification suite locally with Node.js:

```bash
node tests/verify.mjs
```

The verifier validates HPOS declarations, WooCommerce cart/order hooks, nonce and escaping coverage, `theme.json` v3 locks, HTML structure and craft constraints, asset presence, slide viewport rules, and Upwork copy limits.
