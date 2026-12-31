# HashNut Crypto for Paid Memberships Pro

Charge for memberships in USDT and USDC with Paid Memberships Pro, paid straight into wallets you control.

Members pay on the HashNut payment page, and the membership updates by itself once HashNut confirms the payment on-chain. Crypto can't be charged automatically, so renewals are invoices with a payment link. HashNut never holds your funds or keys.

## Requirements

- WordPress 6.7 or later and PHP 7.4 or later.
- Paid Memberships Pro 3.x. Tested with 3.9.4 on WordPress 7.2.
- Currency USD or NGN. NGN is converted at HashNut's Nigerian market rate.
- WordPress cron running, for renewal invoices.
- A HashNut account. The Free plan covers $1,000 a month in payments.

## Install

1. Download `hashnut-crypto-for-pmpro-0.1.2.zip` from the [latest release](../../releases/latest).
2. In WordPress, go to Plugins > Add New > Upload Plugin, upload the zip and activate it.
3. In HashNut, open Apps > Paid Memberships Pro > Set up. It creates a key and adds the webhook endpoint.
4. In Memberships > Settings > Payment Gateway, choose HashNut (USDT / USDC), click Edit, paste the key and secret, and save.
5. Back in HashNut, click Check connection.

The Sandbox/Testing gateway environment uses your Sandbox keys, so you can try it with free test tokens first.

## Links

- [See how HashNut works](https://demo.hashnut.com/start)
- [Paid Memberships Pro setup guide](https://business.hashnut.com/docs/donations-memberships#pmpro)

## License

GPLv2 or later. See [LICENSE](LICENSE).
