=== Thenia – AI Email Marketing for WooCommerce ===
Contributors: theniaio
Tags: woocommerce, email marketing, abandoned cart, marketing automation, ai
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI email marketing for WooCommerce. Thenia emails every customer the right product at the right moment, on its own. No subscription.

== Description ==

**Your store already knows what each customer wants next. Thenia sends it.**

Thenia is AI email marketing built for WooCommerce. It learns from your orders and your catalog, then emails each customer the products that fit them, at the right time. No lists to build. No flows to set up.

Connect your store, pick your automations, and Thenia takes it from there: who gets an email, which products they see, and when it goes out.

= Why store owners choose Thenia =

* **Turn it on and get back to running your store.** No flows, segments or schedules to build. Thenia decides what each customer gets and when.
* **Real recommendations, not blasts.** Every email is built around what that customer bought, browsed or left in their cart, without pushing products they already own.
* **No subscription. No monthly fee.** You're only charged on sales attributed to a click in a Thenia email or to a Thenia coupon.
* **It gets what you sell.** Thenia knows what your customers reorder, what they buy once, and what they buy together, so every email shows the right products.

= Automations and campaigns =

* **Abandoned cart** – a reminder with a link that brings the cart back on any device.
* **Browse abandonment** – a follow-up for known customers who looked at a product and left.
* **Welcome** – greet new subscribers from your signup pop-up, with an optional welcome coupon.
* **After purchase** – products that go with what they just bought.
* **Repeat purchase** – a reminder when they're likely ready to buy again.
* **Win back inactive customers** – a reason for customers who stopped buying to come back.
* **VIP customers** – help your best customers discover product categories they haven't bought from yet.
* **Back in stock, price drop and new arrivals** – updates on the products each customer cares about.
* **Picked for you** – a weekly selection based on each customer's interests.
* **Seasonal campaigns** (Black Friday, Christmas, sales, holidays) – ready ahead of time for you to review, edit or skip.
* **Your own campaigns** – describe who you want to reach in plain words, and Thenia finds those customers.

= How it works =

1. Install the plugin and click **Connect to Thenia**.
2. Thenia studies your products and order history and shows you the sales opportunities it finds.
3. Turn on the automations you want. Thenia handles the rest.

= You're always in control =

* Nothing goes out until you turn on an automation.
* Preview every email exactly as your customer will see it, and send yourself a test first.
* See every upcoming email and stop any of them before it's sent.
* Leave any customer out of your emails.
* Before every send, Thenia checks that products are in stock and that images load.
* Every email has an unsubscribe link, and every unsubscribe is honored.
* See every order that came from a Thenia email on the Performance screen in the Thenia app.

= Built to protect your sales =

Each plugin feature runs on its own, so if one fails, your storefront, cart and checkout keep working. Data is sent after the page loads, to avoid slowing down your store.

= Pricing =

No subscription. No monthly fee. You're only charged on sales attributed to a click in a Thenia email or to a Thenia coupon. See pricing in the Thenia app.

You'll need a Thenia account, and you can create one while you connect. The plugin does nothing until your store is connected.

== Installation ==

1. Install and activate WooCommerce.
2. Install this plugin from Plugins → Add New, or upload the folder to `/wp-content/plugins/`, and activate it.
3. You'll be taken to WooCommerce → Thenia. Click **Connect to Thenia**.
4. Sign in to Thenia (or create an account) and confirm that this site is your store.
5. Approve WooCommerce's access screen. You'll return to the Thenia app with your store connected.
6. In the Thenia app, choose which automations to turn on.

== Frequently Asked Questions ==

= Do I need a Thenia account? =

Yes. The plugin connects your store to Thenia, and Thenia prepares and sends the emails. You can create an account while you connect.

= How much does it cost? =

No subscription, no monthly fee. You're only charged on sales attributed to a click in a Thenia email or to a Thenia coupon. You can see those sales, and the pricing, in the Thenia app.

= Do I have to build flows, lists or segments? =

No. Just pick your automations. Thenia decides which emails and products fit each customer, and when to send them.

= Is it a newsletter plugin? =

No. Instead of one newsletter for everyone, Thenia tailors the content, the products and the timing to each customer.

= Does Thenia send emails without my approval? =

No. Nothing goes out until you turn on an automation in the Thenia app, and you can preview every email and send yourself a test first.

= Where do I customize email content and discounts? =

In the Thenia app. The plugin has a single screen (WooCommerce → Thenia) that shows the connection status, with Resync and Disconnect buttons.

= Will the plugin slow down my store? =

No. Data is queued on your site and sent after the visitor's page has loaded, with short timeouts. Page loads, the cart and the checkout never wait for Thenia. Only signup form submissions and opening or saving email preferences from a Thenia email require a live response from Thenia, with timeouts of a few seconds.

= What happens if something goes wrong in the plugin? =

Only that feature stops. Your site, cart and checkout keep working, and the error is reported to Thenia, without personal data, so it can be fixed.

= Does it work with the block checkout and HPOS? =

Yes. It supports the classic and block checkout, and WooCommerce's High-Performance Order Storage.

= Can I use it together with another abandoned cart plugin? =

Yes, but your customers could get two reminders. Thenia spots other abandoned cart plugins so you can turn one off.

= How does Thenia handle privacy and GDPR? =

Customers can unsubscribe from every email. Thenia is included in WordPress's personal data export and erase tools, the plugin follows consent plugins that support the WP Consent API, and only the order data Thenia needs leaves your site. See the Privacy Policy and the Data Processing Agreement.

= What happens when I disconnect or delete the plugin? =

Disconnecting stops all sending and removes the WooCommerce access key the plugin created; nothing is deleted in Thenia. Deleting the plugin also removes its own tables and settings from your site.

== Screenshots ==

1. Your store analysis in the Thenia app: your customers, your products, and the sales opportunities Thenia found.
2. Automations in the Thenia app: turn on what you want, and Thenia handles who, what and when.
3. An email preview, exactly as your customer will see it, with your store's logo and colors.
4. Performance in the Thenia app: the sales each automation brought in.

== External services ==

This plugin requires an account with **Thenia** (https://app.thenia.io), an AI email marketing service that analyzes store data and prepares and sends emails. No data is sent until a store manager clicks "Connect to Thenia" and confirms the connection in the Thenia app.

After the connection, the plugin sends to Thenia, signed with your store's own secret:

* **Store history and catalog** – existing orders and products in batches after connection; product names, prices, stock, categories, images, links, and price tax settings.
* **Order updates** – created, updated, refunded, or deleted orders in WooCommerce REST format, including customer contact and billing/shipping details, products, totals, coupons, status, payment type only (not method, title, or transaction ID), and invoice/VAT custom fields only.
* **Carts and browsing** – when the respective automation is enabled: cart contents and checkout email/first name; product views and time on page for logged-in customers or visitors from Thenia emails only. Anonymous visitors are not tracked.
* **Signups and preferences** – when the signup form is enabled: email, first name, displayed consent text, page, and impression counts by device type; customer choices on the email preferences page opened from a Thenia email.
* **Diagnostics** – periodically: plugin, WordPress, WooCommerce and PHP versions; PHP memory limit, WP-Cron status, time zone, currency; store name, logo, icon, URL, address, contact and admin email, phone; privacy, cart and checkout page URLs; queue and history totals; names of other active abandoned cart plugins. Error reports identify the failed feature and location, with email addresses and long numbers removed.
* **Disconnection and privacy requests** – disconnect or uninstall notices; a customer's email address when WordPress personal data export or erasure is requested, so Thenia can include or erase the data it holds.

The WooCommerce REST API key approved during connection is read-only: Thenia uses it to read orders, products, customers, and basic store details, and it can't change anything in your store. The plugin itself makes the only changes Thenia needs, through signed requests checked against your store's own secret: it creates and removes Thenia's own coupons, and, only if you turn on free shipping with Thenia coupons in the Thenia app, it adds a "free shipping with a valid coupon" method to your shipping zones and removes that same method when you turn the option off. It never touches your own coupons, your other shipping methods, your settings, users, plugins, or code. Signed requests from Thenia also switch the plugin's own features, coupon eligibility for sale items, temporary pauses, and interrupted history transfers.

Cookies (listed in your consent plugin's cookie policy):

* `thenia_click` (marketing, 30 days) – email attribution.
* `thenia_known` (marketing, 30 days) – identifies visitors from Thenia emails, for signup form suppression and product view reporting.
* `thenia_customer` (preferences, 2 years) – suppresses the signup form for existing customers and subscribers.
* `thenia_signup_at` (preferences, 1 year, also in local storage) – limits signup form frequency.

The plugin uses WooCommerce's cart session and respects consent plugins supporting the WP Consent API.

* Terms of Service: https://app.thenia.io/terms?lang=en
* Privacy Policy: https://app.thenia.io/privacy?lang=en
* Data Processing Agreement: https://app.thenia.io/dpa?lang=en

== Changelog ==

= 1.6.0 =
* Thenia now connects with read-only access to WooCommerce. The plugin itself creates and removes Thenia's own coupons, and the optional free shipping method for those coupons. Nothing else in your store can be changed from Thenia.

= 1.5.6 =
* Fixes from the WordPress.org review. Same features as 1.5.5.

= 1.5.5 =
* Fixes from the WordPress.org review. Same features as 1.5.4.

= 1.5.4 =
* First release on WordPress.org.

== Upgrade Notice ==

= 1.6.0 =
New connections give Thenia read-only access to WooCommerce. Thenia's coupons are now created and removed by the plugin itself.

= 1.5.4 =
First release on WordPress.org.
