=== Connect Agent for WooCommerce ===
Requires at least: 6.5
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPL-3.0-or-later

Lets your customers connect their own AI agent, from any provider, to their account.

== Description ==

Preview release. Tried end to end on a test shop with a live provider (twoyoo.com): connection, order updates, replies and an approved request. Not yet used by a live shop.

* Customers find "Your agent" in My account and press Connect Agent.
* Order updates and your notes to the customer reach their agent. Their replies show on the same page.
* Their agent can ask to read one of their orders, add a note to it, or ask you to cancel it. Their provider must have the customer approve each request. None of this moves money.

This is the website side of xAgentConnect v0.1 (https://xagentconnect.com).

== Installation ==

1. Your shop needs https, at the root of its domain, with pretty permalinks. PHP needs openssl, sodium, curl, intl and mbstring.
2. Upload the zip in Plugins > Add new, and activate it.
3. WooCommerce > Connect Agent: choose what agents may ask for.

== What leaves your shop ==

To the provider a customer chooses: their messages (order number, status, your notes), and the answers to the requests they approve. Nothing is sent for customers who have not connected an agent.

A full page cache or a firewall must let through /.well-known/agent-client/, /agent/ and /mcp.
