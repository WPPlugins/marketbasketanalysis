=== MarketBasketAnalysis for WooCommerce ===
Contributors: brian48x
Tags: woocommerce, frequently bought together, bundles, cross-sell, recommendations
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.18.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Use your WooCommerce orders to find two products that go together, rank each pair by estimated profit, and see what it earns.

== Description ==

Find your most profitable bundles.

MarketBasketAnalysis checks your WooCommerce orders for two products that go together. It ranks each pair by estimated profit a month. Cost comes from WooCommerce Cost of Goods Sold, so there is nothing to type.

= What you can do =

* Show a pair on your product pages in the Frequently bought together section. One button adds every item shown to the cart.
* Turn a pair into a bundle. The plugin creates the bundle discount and applies it in the cart once a shopper has every item.
* Add the Bundle Builder section to a product page. Shoppers add the set to the cart in one step.
* See the profit and revenue each pair and bundle earned on Results, from orders within 14 days, with CSV export.

= Runs on your server =

Checking your orders happens inside your WordPress install. Individual orders and customer records never leave your server. It works with High-Performance Order Storage and with classic order tables.

= Free and Plus =

Everything in this plugin works with no license and no account. Nothing in it is locked.

MBA Plus is a paid service that runs on our servers. It adds MBA's AI, so AI suggestions for products with no pair yet need no AI key of your own. On any plan, you can use your own Anthropic or OpenAI key instead. Your own key is always used first.

To get Plus, click Get Plus in Settings or use the [install page](https://www.marketbasketanalysis.com/install?platform=woocommerce&plan=plus). Your license key arrives by email.

== Installation ==

1. In wp-admin, go to Plugins, Add New, search for "MarketBasketAnalysis", then install and activate it. WooCommerce must be active.
2. Go to WooCommerce, MBA: Dashboard to check your orders.
3. Add the Frequently bought together section to your product pages in the editor or with the `[mbawoo_fbt]` shortcode.
4. For Plus, paste the license key from your email into WooCommerce, MBA: Settings, General tab, Connect MBA Plus, License key, then save.

The [WooCommerce quick start](https://www.marketbasketanalysis.com/docs/woocommerce) has more detail.

== Frequently Asked Questions ==

= Do I need to enter product costs? =

No. The plugin reads WooCommerce Cost of Goods Sold. A pair with no cost ranks by how often the products sell together.

= My store has few orders. Will I see pairs? =

Pairs come from your orders, so a new store sees fewer. Pairs bought together fewer than 3 times are marked Low evidence and listed last. For products with no pair yet, AI suggestions can fill in with your own AI key or with MBA's AI on Plus. Shoppers see a suggestion only after you choose to show it.

= Will it slow down my site? =

No. Checking your orders runs in the background. The sections on your store read pairs saved in advance, so a product page does no extra work.

= Where does my data go? =

Checking your orders runs on your server and sends nothing out. The AI features are optional. They send product details such as names, categories and prices, and counts such as how many orders hold a pair. They never send customer names, email addresses or individual orders. The External services section lists each service, what it receives and when.

= How is AI billed? =

With your own key, the provider bills you, and you can set a monthly token cap in Settings. MBA's AI is included with Plus up to a monthly allowance. Settings shows how much you have used.

= Can I change how the sections look? =

Yes. Each section has its own CSS classes, such as `.mbawoo-fbt`. Override them in your theme's stylesheet, or use the section's color and layout controls in the editor.

= Where do I get support? =

Post in the [support forum for this plugin](https://wordpress.org/support/plugin/marketbasketanalysis/). For anything with private store details, email support@marketbasketanalysis.com.

== External services ==

This plugin works without any external service. By default, no data leaves your WordPress install: nothing below runs until you enter an MBA Plus license key, add an AI provider key, set an error-reporting DSN, or enter a webhook URL. Mining, recommendations, and the storefront widgets always run on your own server.

Every request below goes from your server straight to the service named, with credentials you supply. WordPress adds its standard user agent header to these requests, which includes your site address.

= MBA Plus (license check) =

MBA Plus is MarketBasketAnalysis's own paid hosted service. The plugin contacts it only after you enter a license key under Settings, General, Connect MBA Plus. With the field empty, no request is made.

* Where: https://app.marketbasketanalysis.com/api/v1/license/validate
* What is sent: the license key, your site address, the plugin name, and the plugin version.
* When it is sent: when you save a key, and then about twice a day while a key is saved (the answer is cached for 12 hours), when an admin screen or a hosted service needs the license status. Removing the key stops it.

The Get Plus button only opens https://www.marketbasketanalysis.com/install in a new tab; the plugin sends nothing to it.

This service is provided by MarketBasketAnalysis, the makers of this plugin: [Terms of Service](https://www.marketbasketanalysis.com/terms), [Privacy Policy](https://www.marketbasketanalysis.com/privacy).

= MBA's AI (managed AI, with MBA Plus) =

MBA's AI runs the AI features on MarketBasketAnalysis's servers, so no AI key is needed. It is off by default: it runs only when MBA Plus is connected AND you tick "Use MBA's AI for suggestions (sends product names, categories and prices to MBA's servers)" on the AI tab of Settings, AND no AI key of your own is saved (your own key always takes priority). Every request carries your license key and your site address.

* Where: https://app.marketbasketanalysis.com/api/v1/ai/pairings, /api/v1/ai/sense-check, /api/v1/ai/bundle-copy and /api/v1/ai/usage.
* Pairing suggestions: after each completed analysis, your published products (up to 5,000 per request), each as product ID, name, first category, price, and cost when one is set, plus the IDs of the products with no order history yet. A product the service already answered for is not asked about again for 30 days, and nothing is sent when every product has order history or a suggestion.
* Sense check: after each completed analysis, up to 100 of your top pairs, each as the two product names and first categories and how many orders held both.
* Bundle copy: the names of the products in a bundle, when you ask for AI bundle copy.
* Usage: when you open the AI tab with MBA's AI on, a request for this month's usage (cached for ten minutes). Nothing but the license key and site address is sent.

Never sent: customer names, email addresses, postal addresses, phone numbers, IP addresses, or individual orders. The service passes the catalog text to an AI provider to produce the answer.

This service is provided by MarketBasketAnalysis, the makers of this plugin: [Terms of Service](https://www.marketbasketanalysis.com/terms), [Privacy Policy](https://www.marketbasketanalysis.com/privacy).

= AI features: what they send and when =

The AI features (the ai_catalog engine, the sense check, bundle copy, the weekly plan, and shopper-facing rationales) send prompts to Anthropic or OpenAI, whichever you pick under Settings, AI, Advanced: Use your own AI key instead, using your own API key. With no key saved, every AI feature is inert and no request is made.

What is sent, per feature:

* ai_catalog engine: up to 500 published products, each as product ID, SKU, name, first category, and price. Order history is not sent.
* Sense check: up to 100 of your top pairs from the latest analysis, each as the two product names and first categories and how many orders held both.
* Bundle copy: the titles (or SKUs) of up to eight products in the bundle.
* Shopper-facing rationales: two product titles and the first category of each, the pair's co-purchase statistics (how many baskets contain both, confidence, support, lift), and the reply language.
* Weekly plan: your store's hostname, the week date, up to 10 top opportunities (product SKUs, action, score, estimated profit), up to 5 approved bundles (SKU, status, lift, confidence), the number of mining jobs, up to 3 highest-margin products (SKU and title), and up to 5 substitution pairs (SKUs and score). Only when a B2B plugin (B2BKing, WooCommerce B2B, or Wholesale Suite) is active, it also sends up to 5 customer-group totals: the group ID or wholesale role, the number of customers in the group, total spend, and the top product IDs with units sold.

Never sent: customer names, email addresses, postal addresses, phone numbers, IP addresses, or individual orders. Order history reaches the provider only as the aggregate counts and scores listed above.

When it is sent:

* ai_catalog engine: when a mining job runs with the ai_catalog engine, which happens only when you pick that engine on the Jobs page or in setup, or make it the default engine with Auto-run mining turned on (off by default).
* Sense check: once after each completed analysis, while your own key is saved.
* Bundle copy: when you click Draft AI copy on the Bundle proposals page.
* Weekly plan: once a week, only if you turn on the weekly plan email (off by default).
* Shopper-facing rationales: when an app using one of your plugin API keys requests a rationale for a product pair that has no cached rationale. Rationales stay cached for 30 days. The storefront widget only reads cached rationales and never calls the provider itself.

= Anthropic API =

Anthropic's Claude API is a large language model service. The plugin uses it for the AI features above when Anthropic is your provider (the default). Requests go to https://api.anthropic.com/v1/messages with the API key you enter under Settings, AI, and Anthropic bills you directly. The data and triggers are the ones listed under "AI features: what they send and when".

This service is provided by Anthropic, PBC: [Commercial Terms of Service](https://www.anthropic.com/legal/commercial-terms), [Privacy Policy](https://www.anthropic.com/legal/privacy).

= OpenAI API =

The OpenAI API is a large language model service. The plugin uses it for the AI features above when you choose OpenAI as your provider under Settings, AI. Requests go to https://api.openai.com/v1/chat/completions with the API key you enter, and OpenAI bills you directly. The data and triggers are the ones listed under "AI features: what they send and when".

This service is provided by OpenAI: [Business Terms](https://openai.com/policies/business-terms/), [Privacy Policy](https://openai.com/policies/privacy-policy/).

= Sentry (optional error reporting) =

Sentry is an error-monitoring service. The plugin reports errors to it only if you set a Sentry DSN, either with the MBAWOO_SENTRY_DSN or MBAWOO_REPORTS_SENTRY_DSN constant in wp-config.php or by saving a DSN to the mbawoo_sentry_dsn option. There is no settings screen for it, and with no DSN set the plugin makes no Sentry request. Reports go to the host in your DSN (for Sentry's hosted service, an ingest.sentry.io address).

* What is sent: the error type and message, the stack trace (file paths, line numbers, function names), your server's hostname, the plugin and WordPress versions, and a tag naming the plugin task that failed. No order data, customer data, or product data is added.
* When it is sent: when a plugin cron job or REST handler catches an error, and when an uncaught exception or fatal PHP error ends a request. PHP reports uncaught errors site-wide, so an error from other code on the site can be reported too.

This service is provided by Functional Software, Inc. (Sentry): [Terms of Service](https://sentry.io/terms/), [Privacy Policy](https://sentry.io/privacy/).

= Job notification webhook (a URL you choose) =

If you enter a URL in Settings, Notifications, Job completion webhook URL, the plugin sends a JSON POST to that URL after every mining job completes or fails. You choose the destination, so its terms and privacy practices are those of whoever runs that URL.

* What is sent: the event name (job completed or job failed), the job ID, your site URL, a result summary (job status, number of rules found, number of orders analyzed, run time, and the error message when the job failed), and a timestamp. If you set a webhook signing secret, the request carries an HMAC-SHA256 signature header.
* When it is sent: after each mining job, only while a webhook URL is saved. Leave the field blank to turn it off.

= Switched off in this release =

The plugin files also contain code for features that are switched off in this release. They have no screen, no scheduled task, and no setting, and they make no requests. They are listed here because the code names an outside service.

* Notion page sync. The code names the Notion API (https://api.notion.com/v1). Switched off: no request is made to Notion. Notion is provided by Notion Labs, Inc.: [Terms and Privacy](https://app.notion.com/p/Terms-and-Privacy-28ffdd083dc3473e9c2da6ec011b58ac), [Privacy Policy](https://www.notion.com/trust/privacy-policy).
* Catalog enrichment, the AI chat, and the autonomous agent. Their code calls the same Anthropic and OpenAI addresses listed above. Switched off: they make no requests, with or without an API key.
* Feature request form. Its code sends an email to the MarketBasketAnalysis team through your site's own mailer (wp_mail). Switched off: the form has no screen and no email is sent.

= Emails from your own site =

Setup tips, the weekly plan email, and job alert emails go through WordPress's own wp_mail function and whatever mail service your site already uses. The plugin adds no mail provider of its own. Setup tips are off by default and turn on with a checkbox in the setup hub or in Settings, Notifications. The weekly plan email is off by default, and job alert emails go out only when you enter an alert address in Settings, Notifications.

== Screenshots ==

1. The ranked list of suggested pairs.
2. The Frequently bought together section on a product page.
3. The Bundle Builder section on a product page, with a running subtotal, the bundle discount and one Add to cart button.
4. The Jobs page, where you run a check of your orders and see completed runs.
5. The API keys page, where you create read-only keys for the REST API and MCP.
6. Settings.

== Changelog ==

= 0.18.0 =
* Changed: the list shows each pair once and says which product to recommend.
* Changed: with no product cost set, the list says in plain words how strongly products sell together.
* Changed: pairs bought together fewer than 3 times are marked Low evidence and listed last, with no profit figure.
* Changed: profit a month is the extra units a pair sells beyond what sells anyway, times price less cost.
* Changed: setup takes three clicks from activation to the section on your product pages, with no theme editing.
* Added: Connect MBA Plus. Paste a license key in Settings to connect the hosted services. Everything on your server stays available to everyone.
* Added: AI suggestions for products with no sales yet appear in their own group, with a reason. Shoppers see one only after you choose to show it.
* Security: your own AI keys are stored encrypted.

Older entries are at [marketbasketanalysis.com/changelog](https://www.marketbasketanalysis.com/changelog).
