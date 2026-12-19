=== ZoneProof – Shipping Zone Tester for WooCommerce ===
Contributors: zeeshansardar08
Tags: shipping zones, woocommerce shipping, shipping, woocommerce, debug
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Test WooCommerce shipping zones, troubleshoot missing shipping methods, and catch the wrong zone for a postcode or ZIP code before customers do.

== Description ==

Are your WooCommerce shipping zones not working as expected? Are customers seeing the wrong shipping rates, or no shipping methods at all?

WooCommerce uses the first shipping zone that matches a customer's address. A broad zone placed above a specific one, an overlapping postcode range, or a quick edit to your zones can quietly change what customers are offered.

ZoneProof lets you test this from your dashboard, without placing test orders. Save sample destinations with the zone you expect. ZoneProof shows the zone each one actually matches, the shipping methods that zone offers, and an estimated cost for core methods. After you add, edit, reorder, or delete a zone, it rechecks every destination on the next admin page load and warns you about any mismatch.

= What shipping problems can it help with? =

* Shipping zones not working because of zone order or overlapping regions.
* Shipping methods not showing at checkout for some addresses.
* A postcode or ZIP code range that does not match the zone you meant.
* Free shipping not showing because of a minimum order or coupon setting.
* A zone change that breaks shipping for destinations you were not looking at.

= Key features =

* Save up to 100 test destinations by country, state, and postcode, each with its expected zone.
* See the expected zone, the actual zone, and a Pass or Zone mismatch result for every destination.
* See the shipping methods each destination gets, with estimated costs for flat rate, free shipping, and local pickup.
* Automatic rechecks after zone changes, with an admin notice when a destination moves to another zone.
* Export checks to CSV and import them on another store.
* Run every check from WP-CLI, with a failing exit code for deploy scripts.

= Shipping regression testing =

Most shipping mistakes appear after a change, not on day one. Your saved destinations work like a regression test suite for shipping zones: add a check for each region you ship to, and ZoneProof tells you when a later change moves one of them to a different zone. Renaming a zone keeps your checks working. Deleted zones are flagged.

= Who is it for? =

* Store owners and eCommerce managers who want to confirm shipping before and after changes.
* Developers and agencies who set up shipping for clients and need proof it still works after handover.
* QA testers and maintenance teams who check stores after updates.
* Developers who run WP-CLI checks in deploy pipelines.

= Compatibility =

Works with WooCommerce 8.9 or later, High-Performance Order Storage (HPOS), and the Cart and Checkout blocks. Zone matching uses WooCommerce's own code, so it works with any shipping method, including table rate and live carrier plugins. Cost estimates cover core methods only.

= Privacy and performance =

ZoneProof runs only in the WordPress admin and WP-CLI. Nothing is added to your storefront, cart, checkout, or REST API. Data stays in your WordPress database, and the plugin makes no external requests. Use sample locations, not customer names or street addresses.

= Limitations =

Costs are estimates for one sample item with no shipping class, excluding tax. Shipping classes, coupons, and live carrier quotes are not calculated, and other methods show "Check at checkout". ZoneProof is not a checkout simulator: confirm final rates with a real checkout.

ZoneProof is built and maintained by [Muhammad Zeeshan Sardar](https://zeeshansardar.com) at [Zignites](https://zignites.com).

== Installation ==

1. Install and activate WooCommerce 8.9 or later.
2. Install and activate ZoneProof.
3. Go to WooCommerce > ZoneProof and add a destination with its expected zone.

== Frequently Asked Questions ==

= Why are my WooCommerce shipping zones not working? =

Most often the zone order is wrong. WooCommerce checks zones from top to bottom in WooCommerce > Settings > Shipping and uses the first one that matches the address. A broad zone, such as a whole country, listed above a state or postcode zone takes every address first. Drag the specific zone above the broad one.

= How does WooCommerce shipping zone priority work? =

The zone list order is the priority. Only the first matching zone is used, and only its shipping methods are offered. If no zone matches, "Rest of the world" is used. Zones are matched by continent, country, state, and postcode only, not by city or street.

= Why are shipping methods not showing at checkout? =

The address may match a different zone than you expect, or the matched zone has no enabled methods. Free shipping can also be hidden by a minimum order amount or a coupon requirement. Add a check for that country, state, and postcode to see which zone matches and which methods it offers.

= Why is WooCommerce matching the wrong shipping zone? =

Either a broader zone sits higher in the list, or the postcode is not inside the zone's postcodes, ranges, or wildcards. A check for that postcode shows the zone it matches now and warns you if it changes again later.

= Why is WooCommerce free shipping not showing? =

Free shipping can require a minimum order amount, a coupon, or both. ZoneProof reads these settings and compares the minimum with each check's sample cart value, so you can see whether free shipping applies and why.

= How can I test postcode ranges and ZIP codes? =

Enter one real postcode or ZIP code per check, such as 90210. WooCommerce matches it against exact postcodes, ranges such as 90210...90299, and wildcards such as 902*, as it does at checkout. To cover a range, add checks for its first and last postcode.

= How can I test WooCommerce shipping without placing an order? =

Add a destination under WooCommerce > ZoneProof. Results come from WooCommerce's own zone matching, with no cart, customer, or order needed.

= Can I test shipping before launching my store? =

Yes. Checks need only your shipping zones, so you can test a new store or a staging copy before it takes orders.

= What is the difference between ZoneProof and WooCommerce shipping debug mode? =

Debug mode, under WooCommerce > Settings > Shipping > Shipping options, shows the matched zone for the cart you are viewing, one address at a time. ZoneProof keeps a list of destinations, checks them all at once, and rechecks them after every zone change.

= What do the results mean? =

Pass: the expected zone matches. Zone mismatch: another zone matches now. Expected zone deleted: edit the check and pick another zone. Could not check: WooCommerce hit an error, usually caused by another plugin.

= When do checks run? =

Every time you open the ZoneProof page. After a zone is saved, reordered, or deleted, checks rerun on the next admin page load by a store manager, and a notice shows the result. Nothing runs in the background or on a schedule. Editing a single method's settings does not trigger the notice, because it cannot change which zone matches.

= Does ZoneProof support third-party shipping plugins? =

Zone matching works with any shipping method. Costs are estimated only for flat rate, free shipping, and local pickup. Table rate, live carrier, and other methods are listed as "Check at checkout".

= Does ZoneProof affect checkout performance? =

No. It loads nothing on the storefront, cart, or checkout. Checks run only in the admin and in WP-CLI.

= Can I automate shipping zone tests using WP-CLI? =

Yes. Run `wp zoneproof run`. It exits with code 0 when every check passes and 1 when any check fails, so a deploy script or CI job can stop on a mismatch. With no checks saved it prints a warning and exits with 0. Use `--format=json`, `csv`, or `yaml` for machine-readable output. The command changes nothing.

= How do I move checks to another store? =

Use Export checks, then import the file on the other store. Zones are matched by name, so give them the same names on both stores. If any row has a problem, nothing is imported and the notice lists the rows to fix. Rows matching a saved check are skipped. Files can use commas or semicolons and be up to 100 KB.

= Who can use the tester? =

Administrators, shop managers, and any user with the manage_woocommerce capability.

= What happens when I deactivate or delete the plugin? =

Deactivating keeps your checks. Deleting the plugin removes all of them, on every site of a multisite network.

== Screenshots ==

1. The shipping zone testing page: each destination with its expected zone, actual zone, result, and shipping methods with estimated costs.
2. Adding a test destination by country, state, postcode, and sample cart value, with the zone you expect.
3. The admin notice after a zone change moves a destination into a different shipping zone.
4. Exporting and importing saved test destinations as a CSV file.
5. Running every shipping zone check from WP-CLI, with a non-zero exit code on failure.

== Changelog ==

= 1.0.1 =
* Fix: CSV import no longer fails on servers without the PHP mbstring extension.

= 1.0.0 =
* First stable release.

== Upgrade Notice ==

= 1.0.1 =
Fixes CSV import on servers without the PHP mbstring extension.

= 1.0.0 =
First stable release.
