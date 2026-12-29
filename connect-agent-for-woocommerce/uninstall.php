<?php
defined('WP_UNINSTALL_PLUGIN') || exit;
global $wpdb;
// End every connection at its provider before the keys to do so are gone.
if (class_exists('WooCommerce')) {
    foreach (['Support', 'Versions', 'Jose', 'IJson', 'Http', 'Discovery', 'Connections', 'Revocation', 'Proof', 'Receipt', 'OAuth', 'Trust', 'Schema', 'Playbook', 'Lent', 'Inbox', 'Actions', 'Events', 'Kit'] as $file) {
        require_once __DIR__ . "/includes/core/$file.php";
    }
    foreach (['DbStore', 'Actions', 'Playbook', 'Plugin', 'Account', 'Notifications', 'Orders'] as $file) {
        require_once __DIR__ . "/includes/wp/$file.php";
    }
    try {
        $began = time(); // providers that do not answer must not hold the removal for ever
        $left = 0;
        foreach ((new Xac\Wp\DbStore())->due('connection', PHP_INT_MAX, 200) as $held) {
            if (time() - $began > 30) {
                $left++;
                continue;
            }
            Xac\Wp\Plugin::kit()->oauth->end(['id' => $held['id'], 'value' => $held['value']]);
        }
        if ($left) {
            error_log("[xagentconnect] uninstall: $left connections were not revoked at their provider"); // phpcs:ignore
        }
    } catch (Throwable $e) {
        error_log('[xagentconnect] uninstall: ' . $e->getMessage()); // phpcs:ignore
    }
}
// What the plugin left with the scheduler of WooCommerce: its finished and failed tasks name customers and what was sent.
if (function_exists('as_get_scheduled_actions') && class_exists('ActionScheduler_Store')) {
    try {
        for ($n = 0; $n < 100; $n++) {
            $ids = as_get_scheduled_actions(['group' => 'connect-agent', 'status' => '', 'per_page' => 200], 'ids');
            if (!$ids) {
                break;
            }
            foreach ($ids as $id) {
                ActionScheduler_Store::instance()->delete_action($id);
            }
        }
    } catch (Throwable $e) {
        error_log('[xagentconnect] uninstall: ' . $e->getMessage()); // phpcs:ignore
    }
}
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}xac_records"); // phpcs:ignore
delete_option('xac_wc_key');
delete_option('xac_wc_settings');
delete_option('xac_wc_db');
delete_option('xac_wc_welcome');
delete_transient('xac_wc_checked');
delete_metadata('user', 0, '_xac_wc_messages', '', true);
delete_metadata('user', 0, '_xac_wc_notice', '', true);
// What the plugin kept on orders, where WooCommerce keeps them: as posts, in its own tables, or both.
foreach (['_xac_wc_writes', '_xac_wc_cancel_asked', '_xac_wc_ops'] as $key) {
    delete_metadata('post', 0, $key, '', true);
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like("{$wpdb->prefix}wc_orders_meta")))) {
        $wpdb->delete("{$wpdb->prefix}wc_orders_meta", ['meta_key' => $key]); // phpcs:ignore
    }
}
