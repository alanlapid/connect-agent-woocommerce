# Connect Agent for WooCommerce

Lets your customers connect their own AI agent, from any provider, to their shop account. It is the website side of
[xAgentConnect](https://xagentconnect.com) v0.1, for WooCommerce. Preview release.

- Customers press **Connect Agent** in My account.
- Order updates and your notes reach their agent, and their replies show on the same page.
- Their agent can ask to read an order, add a note to it, or ask you to cancel it. Their provider must have the customer
  approve each request. Cancelling stays your decision, and nothing moves money.

Optional, and off until the shop owner turns each on in WooCommerce > Connect Agent: the parts of the draft for
version 0.2 (version negotiation, one address for events with the doorbell, the owner's passkey proof, receipts, the
acknowledged end of a connection, signed messages, and a playbook with order news, one question and one proposal).
With them off the shop is a site of v0.1, byte for byte in its metadata. Rules, holds and appeals (proposal 0010) are
not built.

## Install

Zip the `connect-agent-for-woocommerce` folder (or take the zip of a release) and upload it in Plugins > Add new. Your shop needs https at the root of its
domain, pretty permalinks, and PHP 8.1 or newer with openssl, sodium, curl, intl and mbstring. Then choose what agents
may ask for in WooCommerce > Connect Agent. Details in [readme.txt](connect-agent-for-woocommerce/readme.txt).

## Tested with

WooCommerce 11.4.1 on MySQL 8.4 with PHP 8.1, against a local test provider. Separately, on a test shop (PHP 8.5, SQLite)
against a live provider, twoyoo.com. Version 0.2.0 and the drafts: WordPress 7.2, WooCommerce 11.4.1, SQLite, PHP 8.3, against the
provider starter kit and the demo provider of the specification on the same machine; not against a live provider. The
same again on MariaDB 10.11 with PHP 8.1, with the upgrade from 0.1.0 and the attacks of `test/security-02.mjs`. Version 0.2.1: on the SQLite shop with PHP 8.3, against the provider starter kit, with the doorbell on and off (`test/e2e-moves.mjs`); not on PHP 8.5. See [test/README.md](test/README.md).

## Licence

GPL-3.0-or-later. The button script in `assets/` is Apache-2.0 (see its NOTICE).
