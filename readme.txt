=== Airsoft Defence for WooCommerce ===
Tags: woocommerce, checkout, airsoft, verification
Requires at least: 6.4
Requires PHP: 8.2
Tested up to: 7.1
Stable tag: 0.5.8
License: MIT
License URI: https://opensource.org/license/mit

Collect an Airsoft Defence member ID at WooCommerce checkout and show the verification result to retailer staff.

== Description ==

Airsoft Defence for WooCommerce adds an optional member ID field to classic shortcode checkout and, on WooCommerce 8.9 or later, the Checkout Block Order information block. Retailers can enable on-device camera scanning.

When a buyer submits an order with a member ID, the plugin checks it through the authorised Airsoft Defence retailer account. Staff can review the initial result, correct an ID and recheck from the order screen. The retailer makes all payment and fulfilment decisions.

Requires WooCommerce 7.9 or later, PHP OpenSSL and an approved Airsoft Defence retailer account. Demo and Production are managed separately.

== Installation ==

1. Install and activate WooCommerce and Airsoft Defence for WooCommerce.
2. Open **WooCommerce → Airsoft Defence** and connect an approved retailer store.
3. Use a Demo member ID to test checkout and staff rechecks before switching new orders to Production.

== External Services ==

The retailer authorises access to [Airsoft Defence](https://airsoft-defence.co.uk/) or [Airsoft Defence Demo](https://demo.airsoft-defence.co.uk/) in the plugin settings. Authorisation uses a store installation identifier, callback URL and OAuth verification data. The plugin sends a member ID or scanned card UUID to the selected service during checkout or a staff-requested recheck. The service returns a verification result. Order check history is stored in WooCommerce. OAuth credentials are stored separately in protected WordPress options. QR images are decoded locally.

[Airsoft Defence Terms of Service](https://airsoft-defence.co.uk/terms-of-service) and [Privacy Policy](https://airsoft-defence.co.uk/privacy-policy).

If a site operator explicitly configures a release-notice feed, the plugin periodically requests version and security-notice metadata from that HTTPS URL. This request carries no Airsoft Defence credentials or order data. Directory releases and updates are served by WordPress.org.

== QR decoder source ==

The bundled fallback is the reader build of [zxing-wasm 1.2.11](https://www.npmjs.com/package/zxing-wasm/v/1.2.11). Its [upstream repository](https://github.com/Sec-ant/zxing-wasm) provides the source and build instructions. The plugin bundles the IIFE reader and reader WASM, with the upstream CDN fallback removed and the JavaScript formatted using Prettier 3.6.2. The wrapper uses MIT and the underlying ZXing C++ portions use Apache 2.0. Licence texts are included in assets/zxing.

== Changelog ==

= 0.5.7 =
* Require permission to edit the selected order before staff defence rechecks and reject invalid order IDs.
* Limit update notices to Airsoft Defence settings and dependency notices to the Plugins screen.

= 0.5.6 =
* Add directory metadata and licence notices.
* Use the WordPress HTTP API and scoped safe redirects.
* Tighten request handling and load QR decoder assets from the store's own origin.

= 0.5.5 =
* Show a confirmation after a QR scan and allow the shopper to switch back to manual entry.

