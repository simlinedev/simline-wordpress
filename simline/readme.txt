=== Simline – SMS from your own phone ===
Contributors: simline
Tags: sms, woocommerce, order notifications, text messages, contact form
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Text your customers from your own number, through your Android phone: WooCommerce order texts, new-order alerts and form alerts.

== Description ==

Simline turns an Android phone you already own into an SMS gateway. This plugin connects your WordPress site to it, so order updates and alerts go out from **your own number**, on your phone plan, and customers can simply reply.

**WooCommerce order texts**

* One message per order status (Processing, Completed, On hold, Cancelled, Refunded, Failed and custom statuses), each turned on or off separately.
* Placeholders: `{first_name}`, `{last_name}`, `{order_number}`, `{order_total}`, `{order_status}`, `{shop_name}` and `{tracking_url}` (from WooCommerce Shipment Tracking or Advanced Shipment Tracking, or your own code through the `simline_tracking_url` filter).
* Live preview and SMS counter (GSM-7 or Unicode, number of SMS).
* An unticked opt-in checkbox at checkout (classic and block checkout). Only customers who tick it are texted automatically. Their choice, the time and the exact wording are stored on the order.
* Each order is texted at most once per status, even if the status changes back and forth.
* Delivery reports land in the order notes: "Text delivered to +33…", or why it failed.
* A "Send text" box on the order screen for one-off messages to the customer.

**Alerts to you and your team**

* A text to one or more of your numbers for every new order, optionally only above an order total.
* A text when someone submits a Contact Form 7 or WPForms form.

**Built to stay out of the way**

* Texts are sent in the background (Action Scheduler, or WP-Cron without WooCommerce), so checkout is never slowed down. Temporary failures are retried.
* Replies and STOP are handled by Simline: a customer who texts STOP is never texted again from your workspace, until they text START.
* Works with WooCommerce High-Performance Order Storage.

= What you need =

* An Android phone with the [Simline app](https://simline.dev/) installed, signed in and connected. It sends the texts, so **it must stay on, charged and online** (Wi‑Fi or mobile data).
* A Simline account and an API key with the "send" and "read" scopes (Simline dashboard, Developers).
* Your phone plan's normal SMS rates apply. Simline itself has a free plan and paid plans: see [simline.dev](https://simline.dev/).

= What it is not for =

Simline sends from a single phone line, at the speed of a phone. It is made for transactional texts to people who asked for them: order updates, alerts, replies. **It is not for bulk marketing or cold outreach.** Carriers block numbers that send spam, and Simline limits new workspaces and suspends abusive ones.

= External service =

This plugin connects to the Simline API at `https://api.simline.dev`, operated by Simline:

* When you save an API key or test the connection: to check the key and to create a webhook so that delivery reports reach this site (`/wp-json/simline/v1/webhook`).
* Each time a text is sent: the recipient's phone number and the text are sent to Simline, which hands them to your phone.
* Delivery reports and phone online/offline events are sent back by Simline to your site, signed with a secret only your site and Simline know.

Nothing is sent to Simline until you add an API key. [Terms of service](https://simline.dev/terms) · [Privacy policy](https://simline.dev/privacy)

== Installation ==

1. Install and activate the plugin.
2. Install the Simline app on your Android phone and pair it at [app.simline.dev](https://app.simline.dev/).
3. In the Simline dashboard, open **Developers** and create an API key with the "send" and "read" scopes.
4. In WordPress, go to **Simline → Settings**, paste the key and save. Add your own number under "Your number for tests" and click **Send test to me**.
5. Go to **Simline → Order texts** to choose which order statuses send a text, and **Simline → Alerts** for new-order and form alerts.

You can also define the key in `wp-config.php` instead of storing it in the database:

`define( 'SIMLINE_API_KEY', 'sl_live_…' );`

== Frequently Asked Questions ==

= Do my customers get texts without agreeing to it? =

No. Order texts only go to customers who ticked the opt-in checkbox at checkout. You can still send a one-off text from the order screen, for example to answer a question about the order.

= What happens when a customer replies STOP? =

Simline records the opt-out and refuses every later text to that number from your workspace, whatever sends it. The plugin notes "the customer replied STOP" on the order. The customer can text START to opt back in.

= Where do replies go? =

To your phone, like any text, and to your Simline inbox. You can answer from either.

= Does my phone have to be on? =

Yes. Texts leave from your phone, so it must be on and connected to the internet. If it is off, Simline keeps the text and your phone sends it when it is back, for up to 24 hours. After that the text expires and the order note says it failed.

= Which number do texts come from? =

From your phone's SIM. With a dual-SIM phone, or several phones, choose the sender in **Simline → Settings → Send from**: a SIM's number or id from the Simline dashboard. Leave it empty to use any online phone.

= My site runs locally or behind a firewall. Will it work? =

Texts are sent either way. Delivery reports use a webhook that Simline can only deliver to a public `https://` address; without it, the plugin checks each text's status a few times on its own.

= Can I send marketing campaigns with this? =

No. See "What it is not for" above.

= Does the plugin store personal data? =

It keeps a log of the texts it sent (number, text, status) for 90 days, to show delivery status and the recent texts list, and stores the opt-in choice on each order. Uninstalling the plugin deletes the log, its settings and the webhook in Simline; consent records and order notes stay with your orders.

= Can I change the opt-in wording? =

Yes, in **Simline → Settings → Checkout opt-in text**. Say who will text the customer and that they can reply STOP.

== Screenshots ==

1. Overview: texts sent from the site, delivery rate, features and recent texts.
2. Order texts: one template per order status, with placeholders and a phone preview.
3. Opt-in checkbox at checkout.
4. Delivery report in the order notes, and the "Send text" box on the order screen.
5. Settings: API key, sender SIM and connection test.

== Changelog ==

= 1.0.0 =
* First release: WooCommerce order texts with checkout opt-in, new-order alerts, Contact Form 7 and WPForms alerts, delivery reports in order notes, manual texts from the order screen.

== Upgrade Notice ==

= 1.0.0 =
First release.
