=== HashNut Crypto for Paid Memberships Pro ===
Contributors: hashnut
Tags: crypto, usdt, usdc, stablecoin, membership
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept USDT and USDC for memberships in Paid Memberships Pro through HashNut. Renewals are invoices with a payment link.

== Description ==

Members choose a level, pay on the HashNut payment page, and the level starts when HashNut confirms the payment.

* The checkout is completed only when HashNut's signed webhook says the payment is complete AND the HashNut order id, the amount and the PMPro order all match. The plugin also checks HashNut when the member returns.
* Renewals: crypto can't be charged automatically. A recurring level paid with HashNut ends one billing cycle after checkout. Seven days before the end date, the plugin creates a renewal order and emails the member a payment link on your site (also shown on the account page). Paying it moves the end date one cycle on. Unpaid: PMPro ends the membership on the end date.
* PMPro's Sandbox/Testing environment uses your HashNut Sandbox keys; Live/Production uses Production.
* Currency USD, or NGN converted with HashNut's Nigerian market rate.

HashNut never holds your money: buyers pay straight to receiving addresses you control.

== Installation ==

1. Install and activate Paid Memberships Pro 3.x.
2. Upload this plugin in Plugins → Add New → Upload Plugin and activate it.
3. In HashNut (Apps → Paid Memberships Pro → Set up), choose the currencies and networks, the environment, and enter your site address. HashNut creates a secret key for this site and sets the webhook address (https://your-site.example/wp-json/hashnut/v1/webhook).
4. Paste the secret key and the webhook signing secret into Memberships → Settings → Payment Gateway → HashNut, and save.

== External services ==

This plugin connects to the services below. Nothing is sent until you enter a HashNut secret key. No names, email addresses, phone numbers or postal addresses are sent.

= HashNut (payments) =

HashNut is the non-custodial payment service this plugin connects your site to (https://hashnut.com). The plugin calls the HashNut API at the "API address" in the settings (default https://api.hashnut.com/lite), with your secret key in the request header.

* When a member submits checkout with HashNut, and when a member opens a renewal payment link: creates a HashNut payment with the PMPro order code and level id, the amount in US dollars, the currency and original amount, the exchange rate and its source, your site's domain, whether it is a renewal, and the return and cancel addresses on your site.
* When the member comes back from the HashNut page, and before a new renewal payment page is created (to cancel the previous unpaid one): reads that payment's status.
* After saving the HashNut gateway settings: one read-only request (the latest payment) so the HashNut dashboard shows your site as connected. The request's User-Agent contains the plugin name and version and your site address.
* HashNut sends webhooks to your site (REST route hashnut/v1/webhook, and hashnut-pmpro/v1/webhook); the plugin checks each one's signature with your webhook signing secret.

HashNut Terms of Use: https://hashnut.com/compliance/terms-of-use/
HashNut Privacy Policy: https://hashnut.com/compliance/privacy-policy/

= HashNut rate service =

Only when your currency is NGN: reads the USDT/NGN rate from {API address}/v1/rates/usdt-ngn when a payment starts (no key, and no site or customer data is sent). Same terms and privacy policy as above.

== Frequently Asked Questions ==

= Does HashNut hold my money? =

No. Payments go straight to receiving addresses you control. HashNut never holds funds or private keys.

= Which coins and networks are supported? =

USDT and USDC on Ethereum, Polygon, BNB Chain, Tron and Solana — the ones you turn on in HashNut.

= How do renewals work? =

Seven days before a HashNut-paid recurring membership ends, the member gets an email with a payment link (WordPress cron must run). The link opens a fresh HashNut payment page; paying it extends the membership by one billing cycle.

= How are refunds handled? =

Send the money back from your own wallet, then record the refund in HashNut and in the PMPro order.

== Changelog ==

= 0.1.2 =
* Checks in with HashNut once after the plugin is activated or updated (when a key is saved), so HashNut's Apps page shows the site as connected.

= 0.1.1 =
* The renewal email writes the date in English ("Dec 14, 2026"), whatever the site language.

= 0.1.0 =
* First release.
