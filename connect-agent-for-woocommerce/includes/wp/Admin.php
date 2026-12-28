<?php
/** WooCommerce > Connect Agent. */
declare(strict_types=1);

namespace Xac\Wp;

use Xac\Discovery;

defined('ABSPATH') || exit;

final class Admin
{
    public static function hooks(): void
    {
        add_action('admin_menu', static function (): void {
            add_submenu_page('woocommerce', 'Connect Agent', 'Connect Agent', 'manage_woocommerce', 'xac-wc', [self::class, 'page']);
        }, 99);
        add_action('admin_post_xac_wc_save', [self::class, 'save']);
        add_action('admin_notices', static function (): void {
            if ($why = Plugin::problem()) {
                echo '<div class="notice notice-error"><p><strong>Connect Agent</strong>: ' . esc_html($why) . '</p></div>';
            }
        });
    }

    public static function parseProviders(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) as $line) {
            [$name, $issuer, $paid] = array_pad(array_map('trim', explode('|', $line, 3)), 3, '');
            if ($name !== '' && Discovery::isHttps($issuer) && !str_contains($issuer, '?')) {
                $out[] = ['name' => mb_substr($name, 0, 80), 'issuer' => $issuer, 'paid' => strtolower($paid) === 'paid'];
            }
        }
        return array_slice($out, 0, 8);
    }

    public static function save(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('Not allowed.', 403);
        }
        check_admin_referer('xac_wc_save');
        $post = wp_unslash($_POST);
        update_option('xac_wc_settings', [
            'actions' => array_values(array_intersect(ShopActions::ALL, array_map('strval', (array) ($post['actions'] ?? [])))),
            'statuses' => array_values(array_map('sanitize_key', (array) ($post['statuses'] ?? []))),
            'notes' => !empty($post['notes']),
            'providers' => self::parseProviders(sanitize_textarea_field((string) ($post['providers'] ?? ''))),
        ]);
        if (!Plugin::problem()) {
            Plugin::kit()->lookAtProviders();
        }
        wp_safe_redirect(admin_url('admin.php?page=xac-wc&saved=1'));
        exit;
    }

    public static function page(): void
    {
        $s = Plugin::settings();
        $box = static fn (string $name, string $value, bool $on, string $label) => printf('<label style="display:block"><input type="checkbox" name="%s" value="%s"%s> %s</label>', esc_attr($name), esc_attr($value), checked($on, true, false), esc_html($label));
        echo '<div class="wrap"><h1>Connect Agent</h1>';
        if (isset($_GET['saved'])) {
            echo '<div class="notice notice-success"><p>Saved.</p></div>';
        }
        echo '<p>Customers find <strong>Your agent</strong> in My account. Your site identifies itself at <code>' . esc_html(Plugin::origin() . '/.well-known/agent-client/client.json') . '</code>.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="xac_wc_save">';
        wp_nonce_field('xac_wc_save');
        echo '<h2>What an agent may ask for</h2><p>The customer approves each request at their provider before it reaches your shop.</p>';
        $labels = ['order_status' => 'Read the status of their own order', 'add_order_note' => 'Add a note to their own order', 'request_cancellation' => 'Ask you to cancel their own order (you decide)'];
        foreach ($labels as $k => $v) {
            $box('actions[]', $k, in_array($k, $s['actions'], true), $v);
        }
        echo '<h2>What the agent is told</h2>';
        foreach (wc_get_order_statuses() as $k => $v) {
            $k = preg_replace('/^wc-/', '', $k);
            $box('statuses[]', $k, in_array($k, $s['statuses'], true), sprintf('Order changes to: %s', $v));
        }
        $box('notes', '1', $s['notes'], 'Your notes to the customer');
        $lines = implode("\n", array_map(static fn ($p) => $p['name'] . ' | ' . $p['issuer'] . (empty($p['paid']) ? '' : ' | paid'), $s['providers']));
        echo '<h2>Customers without an agent</h2><p>Optional. One provider per line, as <code>Name | https://provider.example</code>. Offer more than one if you can. If a provider pays to be listed, add <code>| paid</code>: customers are told.</p>';
        echo '<textarea name="providers" rows="4" class="large-text code">' . esc_textarea($lines) . '</textarea>';
        submit_button();
        echo '</form></div>';
    }
}
