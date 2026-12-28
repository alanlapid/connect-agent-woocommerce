# Connect Agent for WooCommerce

Lets your customers connect their own AI agent, from any provider, to their shop account. It is the website side of
[xAgentConnect](https://xagentconnect.com) v0.1, for WooCommerce. Preview release.

- Customers press **Connect Agent** in My account.
- Order updates and your notes reach their agent, and their replies show on the same page.
- Their agent can ask to read an order, add a note to it, or ask you to cancel it. Their provider must have the customer
  approve each request. Cancelling stays your decision, and nothing moves money.

## Install

Zip the `connect-agent-for-woocommerce` folder (or take the zip of a release) and upload it in Plugins > Add new. Your shop needs https at the root of its
domain, pretty permalinks, and PHP 8.1 or newer with openssl, sodium, curl, intl and mbstring. Then choose what agents
may ask for in WooCommerce > Connect Agent. Details in [readme.txt](connect-agent-for-woocommerce/readme.txt).

## Tested with

WooCommerce 11.4.1 on MySQL 8.4 with PHP 8.1, against a local test provider. Separately, on a test shop (PHP 8.5, SQLite)
against a live provider, twoyoo.com. See [test/README.md](test/README.md).

## Licence

GPL-3.0-or-later. The button script in `assets/` is Apache-2.0 (see its NOTICE).
