=== MyVitalAssistant ===
Contributors: vitalconsulting
Tags: attribution, analytics, keap, woocommerce, tracking
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.6.10
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

First party ad attribution for MyVitalAssistant accounts. Keeps visitor attribution alive in Safari and carries it into your CRM with your leads.

== Description ==

This is the companion plugin for [MyVitalAssistant](https://myvitalassistant.com), a marketing attribution service for businesses that run Keap or HighLevel alongside Google and Meta ads. It requires a MyVitalAssistant account and does nothing until you connect one on its settings page.

It does three things.

**Serves tracking from your own domain.** The MyVitalAssistant tracking script normally loads from a tracking subdomain. Safari treats a first party name answering from a third party network as cloaking and caps its cookie at seven days, which quietly erases the ad click that earned each visitor. This plugin claims one path on your site, /vt/, and forwards it to the MyVitalAssistant collector, so the browser only ever talks to your own domain and the attribution cookie lives its full term.

**Carries attribution into your forms.** When a visitor submits a form built with Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Ninja Forms, Formidable, Elementor Pro, or Keap Opt-in Forms, the plugin sends the submitted email, name, and phone along with the visitor's attribution cookie to your MyVitalAssistant account, which writes the attribution onto the contact in your connected CRM, Keap or HighLevel. No hidden fields to wire.

**Optionally syncs WooCommerce orders.** If you paste an order sync key from your MyVitalAssistant account, paid orders, status changes, and refunds are sent across so your sales reach your CRM and your books with the ad that earned them already attached. This is off until you paste the key. The payload is built field by field on an allow list; order meta beyond WooCommerce's own attribution fields and known CRM ids never leaves your server.

Nothing is stored on your site beyond the plugin settings and a small activity log of the last 100 captures. No database tables are created.

== External services ==

This plugin is a connector for the MyVitalAssistant service, operated by Vital Consulting. It sends data to the collector endpoint you configure, which is https://t.myvitalassistant.com unless support tells you otherwise.

The plugin contacts no external service at all until you connect your account on its settings page. Connecting is the deliberate opt in: every call listed below starts only after you have registered with the service and configured the plugin, and stops the moment you deactivate.

What is sent, and when:

* **Visitor tracking beacons.** When a page loads, the tracking script sends the page URL, referrer, any ad click ids and UTM parameters on the URL, and an anonymous visitor id, through your own /vt/ path to the collector. This runs on every public page view once the plugin is connected.
* **The shape of your page's forms.** Only if Tracking Forms is switched on in your MyVitalAssistant account: once per page per visitor per day, a few seconds after the page loads, the tracking script reads the forms on the page and sends their shape through your own /vt/ path to the collector: each question's label, type, name, placeholder and whether it is required, a dropdown's choices, the button's words, the heading above the form, and the page's address without its query string. Never what a visitor typed, never a hidden field and never a password box. It lets you recreate a form from your site in MyVitalAssistant.
* **Form captures.** When one of the supported form plugins accepts a submission, the plugin sends the submitted email, name, and phone plus the visitor's attribution cookie to the collector, so the lead's contact in your connected CRM receives its attribution.
* **WooCommerce orders.** Only if you paste the optional order sync key: order number, status, totals, line items (with the CRM product and tags you chose on each product, if any), billing name, email, phone and company, coupon and refund details, and WooCommerce's own attribution meta, plus ONLY the checkout fields you chose in your MyVitalAssistant account, are sent when payment completes, when status changes, and when a refund is recorded.
* **Checkout field names.** Only with the order sync key: with each order, the names (never the values) of the order meta keys on that order, so your MyVitalAssistant account can list them for you to choose from, and, before an order is sent, a request (to /order/field-keys on your collector) asking your account which checkout fields you chose.
* **Your trips for sale.** Only with the order sync key: your store's product categories and its published products (each product's title, its stock status and the ids of its categories, never a price, a description or anything about a customer or an order), so a form in your MyVitalAssistant account can offer the trips you have on sale. Sent when you add, change or remove a product or category, and once an hour; an unchanged list is not sent again for a day.
* **Account linking.** When you enter your MyVitalAssistant email on the settings page, the plugin sends that email and your site URL once to look up your account.
* **Your CRM's products, plans and tags.** When you edit a WooCommerce product, the MyVitalAssistant tab asks the collector for the products, subscription plans and tags in your connected CRM (the catalogue), sending only your account id and the access token the service issued when you linked, and the words you typed to search. Only names and ids come back. Nothing is sent when you are not editing a product.
* **Your list of tracking forms.** On the settings page and in the block editor, the plugin asks the collector which forms your account has, sending only your account id and the access token the service issued when you linked. Only each form's name and its short code come back. The answer is cached for twelve hours.
* **Placing a tracking form on a page.** If you place one of your MyVitalAssistant forms with the block or the shortcode, that page loads the form's script from the collector when a visitor views it, and what the visitor types is sent to the collector when they submit. The form itself is stored by the service rather than on this site. Pages with no form placed on them are unaffected.
* **A form that asks as a conversation.** If you set one of your forms to ask its questions as a conversation with an AI assistant (a setting in your MyVitalAssistant account, not on this site), each message the visitor sends goes to the collector as they send it, with the answers given so far. The collector passes it, with your business's name and the form's own questions, to Anthropic's Claude model, which suggests the next question; Anthropic's [commercial terms](https://www.anthropic.com/legal/commercial-terms) and [privacy policy](https://www.anthropic.com/legal/privacy) cover that processing. The service stores none of the conversation: the lead reaches your CRM as an ordinary form submission when the visitor presses Send. To cap how often the assistant can be asked, the visitor's IP address is counted for an hour. If the visitor presses the microphone, their own browser's speech recognition turns their speech into text, and some browsers run that on their maker's servers.
* **A form that sends visitors on with their answers.** If you set a form to send visitors to a web address of your choosing after they submit, and tick the box to add their answers, those answers travel in that address to the page you chose, where that page, its analytics and the visitor's browser history can read them. Off unless you tick it.
* **A daily heartbeat.** Once a day the plugin pings the collector with your account id, your plugin version and your WordPress version, so your MyVitalAssistant dashboard can tell you the install is alive and warn you when something needs attention. On a site running WooCommerce it also sends your WooCommerce version, your store currency, and the name, folder and version number of your active commerce and CRM plugins, so the dashboard can warn you when one of those extensions changes what your order data means. That plugin list is sent only when WooCommerce is present, because that is the only situation the warning applies to. No other plugin list, no post content, no user accounts and no customer records are sent by the heartbeat. It also fetches your own home page from your server once a day to warn you if an old hand pasted tracking tag is still present and double counting.

This data is processed under the MyVitalAssistant [terms of service](https://myvitalassistant.com/terms) and [privacy policy](https://myvitalassistant.com/privacy). You are responsible for disclosing your use of visitor tracking in your own site's privacy policy, and for any visitor consent your jurisdiction requires.

== Installation ==

1. Install and activate the plugin.
2. Go to Settings, then MyVitalAssistant.
3. Enter the email address you sign in to MyVitalAssistant with and press Save. The plugin looks up your account and connects the site.
4. Confirm it worked inside MyVitalAssistant under Settings, then Tracking: "How long your cookie lives" should read 400 DAYS within a few minutes of your next visitor.
5. If you previously pasted the tracking script tag into your theme by hand, remove it. The plugin adds its own, and two copies double count every pageview. The settings page warns you if it finds a leftover one.
6. Optional: paste the order sync key from MyVitalAssistant to send WooCommerce sales across.

== Frequently Asked Questions ==

= Do I need a MyVitalAssistant account? =

Yes. The plugin is a connector for the service and does nothing until you connect an account. It stays inert if you activate it without one.

= What data leaves my site? =

See the External services section above for the complete list. In short: visitor tracking beacons, form submissions with their attribution (and, on a form you set to ask as a conversation, each message as the visitor sends it), an optional WooCommerce order feed you switch on deliberately, and a daily heartbeat that reports your versions and, on a store, which commerce plugins are active. Nothing else. (The optional InfusedWoo settings download is built on your site and handed to your browser; it is not sent to us.) Order meta beyond an explicit allow list never leaves your server, and the tracking path forwards only its own attribution cookie, never the rest of your visitors' cookies.

= Does it slow my site down? =

No. The tracking script loads async. Form captures are sent without blocking, with a two second ceiling, and every capture hook is wrapped so a failure can never break a visitor's form submission. Order sends are the one blocking call, capped at three seconds, because a lost sale matters more than a fast redirect.

= What about GDPR and visitor consent? =

The plugin tracks visitors on behalf of your business, so the same obligations apply as with any analytics or attribution tool: disclose it in your privacy policy and gather whatever consent your jurisdiction requires. The visitor id is anonymous and the attribution cookie contains no personal information; form submissions carry the personal data your visitor typed, which is sent to your own MyVitalAssistant account. A form you set to ask as a conversation also sends what the visitor says to Anthropic's AI model, as described under External services, so name that in your privacy policy too if you use one.

= What happens when I deactivate or uninstall? =

Deactivating stops everything immediately: no script tag, no proxy, no captures, no daily ping. Uninstalling also deletes the plugin's stored settings, its capture log and the CRM choices saved on your products. Nothing else was ever stored on your site.

= Can I use it without WooCommerce? =

Yes. Order sync is a separate opt in and everything else works without WooCommerce installed.

== Changelog ==

= 1.6.10 =
* Settings page: the form capture activity list is tucked under a Troubleshooting heading, and the migration read-out downloads (InfusedWoo and payment plans) now appear only when support turns them on for a site. Nothing about what the plugin sends has changed.

= 1.6.9 =
* Checkout fields: you can choose, in your MyVitalAssistant account, which checkout details (order meta) are sent with an order so they can be written onto the order in your CRM. Only the fields you choose are sent. The plugin also tells your account the NAMES of the order meta keys it sees, never their values, so you can pick from a list. A passport number or any other checkout detail you do not choose never leaves your site.
* Past orders: when your account asks for it (automatically after you save a field choice, or when you press a button there), the plugin sends your past orders again so their checkout details can be written onto the matching CRM orders. It checks hourly. Orders are sent the same way as before, to the same place, and sending one twice never duplicates it.
* Trips for a form: with the order sync key, the plugin tells your account the products you have on sale (titles, stock status and categories only) so a form can offer them as a choice and keep the list current by itself.
* SUMO Payment Plans read-out: the download now also lists each product's own plan settings (deposit rule and balance date). It is read only, sends nothing, and holds no customer details.

= 1.6.8 =
* The menu mark is drawn at a fixed size so a theme or another plugin cannot stretch it over the menu label.

= 1.6.7 =
* The MyVitalAssistant menu item now shows the MyVitalAssistant mark instead of a generic icon.

= 1.6.6 =
* A "Payment plan details" download on the settings page, shown only where a payment plans plugin is active. It is one file made on your site and handed to your browser, showing how deposits and instalments are stored and a few example bookings. Nothing is sent anywhere and nothing is changed; no customer name, contact detail or user id is included.
* The MyVitalAssistant product tab now shows without an order sync key, and accepts a typed numeric id.

= 1.6.5 =
* A MyVitalAssistant tab on each WooCommerce product and variation, like the Keap tab InfusedWoo adds: choose which product in your CRM a sale of it is (or which subscription plan) and the tags a buyer gets once they have paid. The lists come from your MyVitalAssistant account, so this site never holds a CRM key. Where you have chosen nothing, the fields InfusedWoo saved on the same product are used, and the SKU after that.
* The InfusedWoo settings download now also includes InfusedWoo's automation recipes, which the first version missed.

= 1.6.4 =
* On a site running InfusedWoo, the settings page offers a Download InfusedWoo settings button: one file of the Keap setup InfusedWoo keeps on your products and in its own settings, made on your site and handed to your browser. Nothing is sent anywhere, orders and customers are not included, and passwords, keys, tokens and licence keys are blanked.
* MyVitalAssistant is now a menu item of its own in the WordPress admin menu, with an icon, instead of a page under Settings, and the plugin's row of the Plugins screen links to it.

= 1.6.3 =
* If you switch on Tracking Forms in your MyVitalAssistant account, the tracking script now reads the questions on the forms your pages show (their labels and choices, never what a visitor types) once per page per visitor per day, so you can recreate one in MyVitalAssistant, including forms that load by script. Your /vt/ path now relays that small reader and its report like the rest of the tracking.

= 1.6.2 =
* The "Refresh this list" link under your tracking forms, and the editor block's "Set up forms" button, now open the plugin's settings page. Both pointed at an address WordPress refused with "Sorry, you are not allowed to access this page."
* Tested with WordPress 7.1.
* The External services section now describes forms you set to ask as a conversation with an AI assistant, and forms that send visitors on to a web address with their answers.

= 1.6.1 =
* Placed forms no longer disappear from live pages. Saving your settings cleared the account token behind the scenes, so once the twelve hour cache expired the form stopped resolving and visitors saw nothing where it should have been. Re-saving with the same email could not bring it back either, which is what the previous release told you to do. Both are fixed, and an affected site recovers on its next save.
* A tracking form no longer holds up your page when the service is unreachable. A failed lookup used to retry on every single visit and wait up to ten seconds each time, in front of the page your ad traffic lands on. Failures now back off for a few minutes and the last known good list keeps rendering, so a short outage stays invisible to visitors.

= 1.6.0 =
* Place a MyVitalAssistant tracking form on any page. A new block in the editor lists the forms on your account, so there is no code to copy between tabs, and a shortcode is there for themes and page builders that cannot take a block.
* The form stays hosted in MyVitalAssistant. Editing it there updates every page it sits on, with nothing to re-paste here.
* Settings now lists your forms and their shortcodes, with a link to refresh the list the moment you build a new one.
* Sites linked before this version need one press of Save Changes, with the same email still in the field, before the list appears.

= 1.5.4 =
* The daily heartbeat sends its commerce plugin list only on sites actually running WooCommerce. It used to send it everywhere, including sites with no shop at all, where the warning it feeds could never apply. The External services section now describes exactly what the heartbeat carries.
* The tracking path now forwards only its own attribution cookie to the collector. It used to forward the whole cookie header, which on a signed in session included the WordPress login cookie, and nothing on the receiving side ever used it. Attribution is unchanged: the one value it depends on still crosses exactly as before.
* Cookies coming back from the collector are checked by name before they are set, because they are written under your own domain rather than ours.
* Proxied responses always carry a nosniff header, so a mislabelled body cannot be treated as script running with your site's authority.


= 1.5.3 =
* The Form leads switch names Keap's Opt-in Forms among what it controls. It always did control them, and the description listed the other seven, so turning it off did more than it said.

= 1.5.2 =
* The Keap Opt-in Forms listener now verifies the request's nonce before it reads anything, using the same check and the same action string that plugin's own handler runs as its first statement. This plugin accepts exactly the set of requests Keap accepts and never one Keap would reject.
* That listener is only registered when the Keap Opt-in Forms plugin is actually installed. On every other site the endpoint does not exist at all.
* Leads from Keap opt-in forms carry the person's name again. The payload sends the Keap application's name ahead of the contact's, and the older code took the first one it saw.
* Formidable Forms submissions are read through Formidable's own entry API instead of the raw request. No superglobal is touched, and the values arrive keyed by the field's real name, so the name and phone number recorded alongside a Formidable capture are the submitted ones rather than blank.

= 1.5.1 =
* A failed order send now retries once, two minutes later. The collector stores orders under one key per order, so a retry can never duplicate a sale.
* Deactivating the plugin clears any pending retry.

= 1.5.0 =
* Review round from the wordpress.org plugins team, applied in full. Every function, option, hook, and constant now carries the myvita prefix; live sites migrate their stored settings automatically and clean both prefixes on uninstall.
* The Keap Opt-in Forms listener refuses crafted requests: it captures nothing unless the Keap plugin's own handler is registered behind it, holds a burst cap so admin-ajax floods cannot pollute the capture log, and accepts only scalar form values.
* The Update URI header is gone, per directory policy for hosted plugins.

= 1.4.0 =
* Settings panel for what this plugin sends: visitor tracking, form leads, and WooCommerce order sync each get their own switch.
* The daily heartbeat reports the store environment (WooCommerce version, currency, commerce extensions by name and version only) so the dashboard can warn when an extension changes what order data means.

= 1.3.2 =
* The enqueued script carries the plugin version, so Plugin Check runs completely clean.

= 1.3.1 =
* Plugin Check pass. The tracking script is enqueued through the script strategy API with async, superglobal reads are unslashed, and the form listener hooks document why another plugin's nonce is not ours to verify.
* Now requires WordPress 6.3, where the script strategy API arrived.

= 1.3.0 =
* First release in the WordPress.org directory. Earlier versions were distributed directly by MyVitalAssistant.
* First party tracking path with full cookie lifetime in Safari.
* Form capture for Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Ninja Forms, Formidable, Elementor Pro, and Keap Opt-in Forms.
* Optional WooCommerce order sync with an allow listed payload.
* Daily heartbeat and stray tag detection.
