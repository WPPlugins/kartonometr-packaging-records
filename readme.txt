=== Kartonometr — Packaging Records for WooCommerce ===
Contributors: dumbmoneycap67
Tags: woocommerce, bdo, packaging, poland, reports
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Packaging records for WooCommerce in Poland (annual report for the Polish BDO register): packaging profiles, mass calculated from orders, 1 Mg threshold, annual report and CSV export.

== Description ==

Kartonometr helps Polish WooCommerce shops keep packaging-mass records for BDO (the Polish product and packaging register). Kartonometr is an independent tool and is not affiliated with the BDO register or any other entity using the BDO name; BDO is mentioned only descriptively. Records are kept without sending orders to an external service. The admin interface is in Polish.

What the plugin does:

* Product packaging profiles: material (BDO fraction), packaging type (unit, grouped, transport) and mass in grams, with per-variation overrides.
* A default shipping-packaging profile added once to every order (box, filler, tape, film).
* An annual report calculated from WooCommerce orders — including past years, for example for last year's BDO statement. No order limit.
* Totals by material and packaging type, in kg and Mg, with a 1 Mg threshold progress bar.
* A field-by-field table to copy into the BDO statement on products and packaging, plus CSV export for your accountant.
* A choice of order statuses counted in the records (processing and completed by default).
* A warning about order lines without a packaging profile, so the report is never silently understated.

All data stays in your shop's database. Kartonometr sends no orders and no usage statistics anywhere, needs no account and makes no external connections.

The plugin declares HPOS (High-Performance Order Storage) compatibility and also works with legacy order storage, because it reads orders exclusively through the WooCommerce order API.

Note: Kartonometr is a record-keeping tool, not legal advice. Before filing a statement, verify your packaging profiles, data and the current regulations.

== Installation ==

1. Install the plugin from the WordPress.org directory, or upload the ZIP via Plugins → Add New → Upload Plugin.
2. Activate the plugin. WooCommerce must be active.
3. Go to WooCommerce → Kartonometr → Opakowanie wysyłkowe and enter your default box, filler and tape.
4. In each product's edit screen, fill in the "Kartonometr — opakowanie produktu" section.
5. In the "Raport roczny" tab, choose a year and calculate the report.

== Frequently Asked Questions ==

= Does Kartonometr send my shop data anywhere? =

No. Calculations run locally on the order data in your WordPress. The plugin makes no external connections.

= Can I calculate a previous year for the BDO statement? =

Yes. Choose a past year in the annual report; the plugin calculates historical orders using the current packaging profiles. If your packaging changed over time, treat the result as an approximation based on today's profiles.

= Which orders are counted? =

Processing and completed orders by default. You can change the statuses in the report; cancelled and refunded orders are not counted unless you select them.

= What does the 1 Mg threshold mean? =

The progress bar shows the total packaging mass for the year against 1 Mg (1000 kg). A total not exceeding 1 Mg may exempt you from recycling levels and the product fee, subject to de minimis aid documents filed by 15 March; it does not automatically exempt you from all BDO duties — check your situation against the current regulations.

= Is there an order limit, or do I need PRO to calculate the report? =

No. The free plugin has no order limit and no locked report: profiles, historical years, the field-by-field BDO table and CSV export are all included. PRO, when it exists, will be a separate add-on with reminders, a threshold forecast, a GPSR checklist, profile history, bulk import and support.

= Does the plugin work with HPOS? =

Yes. Kartonometr declares HPOS compatibility and reads orders through the WooCommerce API, so it works with both order storage modes.

== Kartonometr PRO ==

The free plugin calculates your packaging records with no order limit. A separate PRO add-on (249 PLN net/year, not yet available) will add BDO deadline reminders, a 1 Mg threshold forecast, a GPSR checklist, packaging-profile history, bulk profile import and support.

== Screenshots ==

1. Annual report with the 1 Mg threshold and the BDO statement table.
2. Default shipping-packaging profile.
3. Packaging profile in the product edit screen.

== Changelog ==

= 0.1.0 =
* First release: product and variation packaging profiles, shipping packaging, annual report from orders (including historical years), 1 Mg threshold, CSV export, HPOS compatibility.
