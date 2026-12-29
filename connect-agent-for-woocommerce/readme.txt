=== Connect Agent for WooCommerce ===
Requires at least: 6.5
Requires PHP: 8.1
Stable tag: 0.2.1
License: GPL-3.0-or-later

Lets your customers connect their own AI agent, from any provider, to their account.

== Description ==

Preview release. Tried end to end on a test shop with a live provider (twoyoo.com): connection, order updates, replies and an approved request. Not yet used by a live shop.

* Customers find "Your agent" in My account and press Connect Agent.
* Order updates and your notes to the customer reach their agent. Their replies show on the same page.
* Their agent can ask to read one of their orders, add a note to it, or ask you to cancel it. Their provider must have the customer approve each request. None of this moves money.

This is the website side of xAgentConnect v0.1 (https://xagentconnect.com).

= Newer features (version 0.2, optional) =

Version 0.2 of xAgentConnect is a draft that is open for comments. Its parts are all off until you turn them on in WooCommerce > Connect Agent, and each works only with providers that have it. Agents connected before keep working as they did. Tried on a local test shop with the test provider of the specification, not with a live provider.

* A passkey signature for each request, which your shop checks itself.
* A signed receipt for each request, and a signed answer when a customer disconnects at their provider.
* Signed messages.
* Answers without waiting: the provider tells your shop when an agent answered.
* What your shop may start: order updates as a kind the customer turns on, a question for a delivery phone number (kept 14 days at most, and deleted when the customer disconnects), and a proposal when an order is delayed. The last two are buttons in "Order actions" of an order.

Not included: the published rules, holds and appeals of that draft.

== Installation ==

1. Your shop needs https, at the root of its domain, with pretty permalinks. PHP needs openssl, sodium, curl, intl and mbstring.
2. Upload the zip in Plugins > Add new, and activate it.
3. That is all: customers find Connect Agent in My account. In WooCommerce > Connect Agent you can press "Check my shop" and choose what agents may ask for.

== What leaves your shop ==

To the provider a customer chooses: their messages (order number, status, your notes), and the answers to the requests they approve. Nothing is sent for customers who have not connected an agent. With the newer features on: also the question or proposal you send from an order, and signed receipts and answers about that customer's requests.

What a customer lends you through their agent (a phone number for one delivery) is kept encrypted, shown only on that order, and deleted when its time ends or the customer disconnects.

A full page cache or a firewall must let through /.well-known/agent-client/, /agent/ and /mcp.

== Changelog ==

= 0.2.1 =
* A phone number that a customer lends now reaches the order when the doorbell is off, or when a ring is lost: after a question the shop looks by itself, a minute after asking and then less and less often, up to once an hour.
* The setting for the doorbell says what happens with it on and with it off.
* When a provider says days later that a customer disconnected, the shop no longer answers that a request had not run if its record of that request may be gone by then.
* Uninstalling also removes the plugin's tasks, finished ones included, from the scheduler of WooCommerce.
* No deprecation notice on PHP 8.5.

= 0.2.0 =
* The optional parts of the draft for xAgentConnect 0.2, all off by default.
* "Check my shop" on the settings screen, a Settings link in the list of plugins, and a notice after activating.

= 0.1.0 =
* First preview.
