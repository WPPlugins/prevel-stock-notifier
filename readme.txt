=== Prevel Stock Notifier for WooCommerce ===
Contributors: prevel
Tags: back in stock, waitlist, stock notification, out of stock, woocommerce
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back-in-stock email alerts for products and variations. Stock-aware waves, double opt-in and queued sending that never slows your store down.

== Description ==

A customer finds the size they want out of stock, leaves an email address, and hears from you the moment it is back. What this plugin does in its own way:

* **Waves when stock is short.** With enough stock everyone is told at once. When 3 items come back for 50 people, the first wave goes to stock × a multiplier you choose, and the rest stay on the list for the next restock.
* **A stock check before every message.** Stock is read again right before each email. If the product sells out in the middle of sending, sending stops and nobody is told about stock that is gone.
* **Double opt-in.** Optionally, an alert starts only after the customer confirms it from a link in their inbox. Each consent is stored with its time, IP address and the version of the consent text.
* **A queue and a rate limit.** A stock change only queues work in Action Scheduler, the queue WooCommerce itself uses. Emails go out in the background at the per-minute rate you set, with an optional limit per person, so an ERP or marketplace stock sync is never slowed down or retried because of notifications.
* **A "Stock alerts" tab in My Account.** Customers see the products they follow and stop any alert with one click; every email also carries one-click unsubscribe (List-Unsubscribe header).

And the rest of what a back-in-stock plugin needs:

* **Variations done right.** Alerts are per variation, the email shows the variation's own price, and on Flatsome a bell on out-of-stock swatches opens the form for exactly that combination.
* **The customer's language.** Each alert remembers the language the customer subscribed in, and the email is sent in that language (WPML and Polylang).
* **A separate SMTP account for alerts** (optional), so busy days never use up the mail quota your order emails depend on.

= What you see in the admin =

* **Requests:** every alert with its status, click and order. Send by hand, in bulk.
* **Report:** how many people wait for which product and size, so you know what to reorder.
* **Log:** every message sent and every error.

= Works with =

* HPOS (custom order tables) and the block checkout.
* WPML and Polylang: customer texts can be translated.
* Any theme. The button and the form follow your theme, or take your own colours, corners and size, with a live preview in the settings. The swatch bell is an extra for Flatsome; other themes show the button under the stock status.

= Pro =

A separate Pro add-on adds WhatsApp notifications through your own WhatsApp Business account, a revenue and conversion report, Excel and CSV export and Chatwoot notes. Everything listed above is in this plugin and works without Pro.

WhatsApp is a trademark of WhatsApp LLC and WooCommerce is a trademark of Automattic Inc. This plugin is not affiliated with, endorsed by or sponsored by WhatsApp LLC, Meta Platforms, Inc. or Automattic Inc.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Open **Stock Notifier → Settings** in the admin menu.
3. Email works right away.
4. Out-of-stock products now show a "Notify me when available" button. You can also place it anywhere with the shortcode `[prevel_stock_notifier id="123"]`.

== Frequently Asked Questions ==

= Will notifications slow down my store or my stock sync? =

No. Nothing is sent in the request that changes the stock. Work is queued and sent in the background at the per-minute rate you set.

= What happens if a product sells out again in the middle of sending? =

Sending stops. Customers who were not yet notified stay on the list and are told at the next restock.

= Can a customer follow several sizes? =

Yes. Each variation is a separate alert.

= The button does not appear on a variable product. Why? =

On a product with sizes or colours, the button appears after the customer picks an option that is out of stock. If that option cannot be picked, the button cannot appear. Check these three places:

1. **WooCommerce → Settings → Products → Inventory → Out of stock visibility.** When "Hide out of stock items from the catalog" is ticked, WooCommerce also removes out-of-stock variations from the product page. Untick it.
2. **Your variation swatches plugin.** Many swatch plugins can hide or disable out-of-stock options. Choose the setting that keeps them visible and clickable (a crossed-out option that can still be clicked works).
3. **Your theme.** Some themes block out-of-stock options in their own code. Ask the theme developer to keep them selectable. Until then you can place the button for one variation with `[prevel_stock_notifier id="VARIATION_ID"]`.

To test, open the product in a private window and pick an out-of-stock size: the button should appear under the add to cart area.

= Does it work with my caching plugin? =

Yes. The form uses a fresh security token when the cached one has expired. With WP Rocket's "Delay JavaScript execution" the plugin's script is excluded automatically.

= How do I delete all data when I remove the plugin? =

Turn on **Settings → Consent and tracking → Delete data on uninstall**, then delete the plugin. Otherwise alerts are kept, so reinstalling never loses your list.

== External services ==

The plugin sends email only. If you enter a separate SMTP account, alert emails are sent through that server. Data sent: the recipient's email address and the email content. The server is one you choose; its terms are those of your mail provider.

No other data leaves your site. The plugin sends no usage data to Prevel.

== Privacy ==

The plugin stores, for each alert: the email address the customer entered, the product, the time and IP address of the consent and the version of the consent text, and the language of the page. A phone number stored with an alert (by version 1.x or an add-on) is included in exports and erasures. It registers with the WordPress personal data export and erase tools (Tools → Export / Erase Personal Data). Suggested text for your privacy policy is added under Settings → Privacy.

== Screenshots ==

1. The button on an out-of-stock product and the alert form.
2. Requests: every alert with its status and order.
3. Report: how many people wait for each product and size.
4. Settings.

== Changelog ==

= 2.1.2 =
* Plugins screen: Documentation and Support links under the description, and a Get Pro link while Stock Notifier Pro is not active.
* Settings: one card that says what the separate Pro add-on adds, with a Get Pro button and a link to the full Pro feature list on getprevel.com. It is not shown while Pro is active.

= 2.1.1 =
* Report: the product table and the summary count only the figures they show (waiting, notified, ordered).
* The revenue of an alert that turned into an order is no longer stored by this plugin. Prevel Stock Notifier Pro 1.2.0 records it itself.
* Security: the visitor IP stored with the consent and used for the hourly limit is REMOTE_ADDR. Forwarded headers (CF-Connecting-IP, X-Real-IP, X-Forwarded-For) are read only when the prevelstock_trust_proxy_headers filter returns true. When every visitor reaches the site through a proxy on the same server, the hourly limit is not applied.
* The "Yes, stop notifying me" page carries a nonce.
* Persian and Chinese (Simplified) translations are no longer included.

= 2.1.0 =
* The button and the form follow your theme out of the box: with no colour chosen the button looks like your theme's add-to-cart button.
* New design settings under Settings → Storefront: form layout (a dialog, or the form inline on the product page), button colours, corners, size, submit button label, show or hide the bell icon and the text under the button, and a custom CSS class.
* A live preview beside the settings shows the changes with your theme's styles before you save.
* A warning appears when the button colour and its text colour are hard to read together.
* Stores updated from an earlier version keep the look they had.
* Translations follow the WordPress glossary and style guide of each language.

= 2.0.1 =
* Fixed: on a variable product the first out-of-stock variation showed a second button that saved the alert without the product.

= 2.0.0 =
* WhatsApp alerts moved to Prevel Stock Notifier Pro; settings and subscribers are kept. This plugin now sends email. Alerts with an email address are sent by email, alerts with only a phone number wait, and Pro 1.1.0 continues WhatsApp where it stopped.
* The consent text version goes up by one when the default consent text changes (here: it now names email only). Earlier alerts keep the version they were given for.
* An alert that no active channel can reach now keeps waiting instead of being marked as failed, and does not take a place in a wave.
* The form asks for an email address only. The default consent text names email.
* Fix: a variation is shown as "Size: M" in every screen. Custom attributes showed their slug before ("size M").
* Fix: the Report shows one row per variation; the same size no longer appears twice.
* Fix: in the Log, a message sent to a phone shows the phone number instead of the email address.
* Fix: on narrow screens the Requests and Report tables show the variation under the product name.
* Tracked links in alerts use utm_campaign=stock-<product ID> on new installs; updated stores keep the "stok-" prefix so their reports continue.
* Dutch and Swedish translations follow the WordPress glossary.
* For developers: notification channels, form fields, admin tabs and settings cards can be added through filters and actions (prevelstock_channels, prevelstock_form_fields, prevelstock_admin_tabs, prevelstock_admin_settings_channels).

= 1.0.1 =
* Fix: "WhatsApp messages per minute" is now applied on its own. Before, the higher of the two per-minute limits was used for both channels.
* Fix: when several products come back in stock at the same time, their alerts share the per-minute limits instead of each starting its own count.
* The Documentation and Support links in the plugin header open getprevel.com.

= 1.0.0 =
* First public release.
* Back-in-stock alerts by email and WhatsApp, per variation. WhatsApp goes through your own WhatsApp Business account (Cloud API) with an approved template.
* WhatsApp setup in seven steps, and a connection section with its own "Save and connect" button: numbers and approved templates are read from the token, the saved token shows only its last four characters, and the connection status is shown on every screen.
* Sending is queued in Action Scheduler, never in the stock update. Stock-aware waves, and limits per minute and per person.
* International phone numbers in E.164 format, optional double opt-in, the customer's language stored with each alert, WPML and Polylang support.
* A "Stock alerts" tab in My Account, one-click unsubscribe and the shortcode `[prevel_stock_notifier id="123"]`.
* No save fails silently: an expired page says "This page has expired. Reload and try again." on the same screen.
* Admin screens in 21 languages.
* Earlier 0.x versions ran on a single store. Upgrading from them keeps every alert, the log and the settings.

== Upgrade Notice ==

= 2.1.2 =
Links to the documentation, support and the Pro add-on. Nothing else changes.

= 2.1.1 =
Security and report changes. If you use Prevel Stock Notifier Pro, update it to 1.2.0 together with this version.

= 2.1.0 =
Design settings with a live preview; new installs follow the theme. Your store keeps its current look after the update.

= 2.0.1 =
Fixes a second alert button on variable products that saved alerts without the product.

= 2.0.0 =
WhatsApp alerts moved to Prevel Stock Notifier Pro; settings and subscribers are kept. If you send WhatsApp alerts, update Pro to 1.1.0 together with this version.
