<?php
/**
 * Plugin Name: Connect Agent for WooCommerce
 * Plugin URI: https://xagentconnect.com
 * Description: Lets your customers connect their own AI agent, from any provider, to their account. Order updates reach the agent; it can ask for actions, which the customer approves first. xAgentConnect v0.1, and the drafts for 0.2 that you turn on.
 * Version: 0.2.1
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * License: GPL-3.0-or-later
 * Text Domain: connect-agent-for-woocommerce
 */
defined('ABSPATH') || exit;

foreach (['Support', 'Versions', 'Jose', 'IJson', 'Http', 'Discovery', 'Connections', 'Revocation', 'Proof', 'Receipt', 'OAuth', 'Trust', 'Schema', 'Playbook', 'Lent', 'Inbox', 'Actions', 'Events', 'Kit'] as $file) {
    require_once __DIR__ . "/includes/core/$file.php";
}
foreach (['DbStore', 'Actions', 'Playbook', 'Plugin', 'Account', 'Notifications', 'Orders', 'Admin'] as $file) {
    require_once __DIR__ . "/includes/wp/$file.php";
}
define('XAC_WC_FILE', __FILE__);
define('XAC_WC_VERSION', '0.2.1');

register_activation_hook(__FILE__, ['Xac\Wp\Plugin', 'activate']);
register_deactivation_hook(__FILE__, ['Xac\Wp\Plugin', 'deactivate']);
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__);
    }
});
add_action('plugins_loaded', ['Xac\Wp\Plugin', 'boot']);
