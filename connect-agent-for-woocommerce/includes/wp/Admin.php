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
        add_action('admin_post_xac_wc_check', [self::class, 'check']);
        add_filter('plugin_action_links_' . plugin_basename(XAC_WC_FILE), static function (array $links): array {
            array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=xac-wc')) . '">Settings</a>');
            return $links;
        });
        add_action('admin_notices', static function (): void {
            if ($why = Plugin::problem()) {
                echo '<div class="notice notice-error"><p><strong>Connect Agent</strong>: ' . esc_html($why) . '</p></div>';
            }
            if (get_option('xac_wc_welcome') && current_user_can('manage_woocommerce')) { // once, after activating
                delete_option('xac_wc_welcome');
                echo '<div class="notice notice-success is-dismissible"><p><strong>Connect Agent</strong> is on: customers find it in My account, and nothing else is needed. <a href="' . esc_url(admin_url('admin.php?page=xac-wc')) . '">Check your shop and choose what agents may do</a>.</p></div>';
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
            'proofs' => in_array($post['proofs'] ?? '', ['requested', 'required'], true) ? $post['proofs'] : '',
            'receipts' => !empty($post['receipts']),
            'notices' => !empty($post['notices']),
            'bell' => !empty($post['bell']),
            'sign' => in_array($post['sign'] ?? '', ['sign', 'promise'], true) ? $post['sign'] : '',
            'playbook' => ['inform' => !empty($post['playbook']['inform']), 'ask' => !empty($post['playbook']['ask']), 'offer' => !empty($post['playbook']['offer'])],
        ]);
        if (!Plugin::problem()) {
            Plugin::kit()->lookAtProviders();
        }
        wp_safe_redirect(admin_url('admin.php?page=xac-wc&saved=1'));
        exit;
    }

    /** Is the shop answering from outside as it should? The site asks itself, as a provider would. */
    public static function check(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('Not allowed.', 403);
        }
        check_admin_referer('xac_wc_check');
        set_transient('xac_wc_checked', self::look(), 300);
        wp_safe_redirect(admin_url('admin.php?page=xac-wc&checked=1'));
        exit;
    }

    /** @return array{ok:bool,text:string} */
    private static function look(): array
    {
        if ($why = Plugin::problem()) {
            return ['ok' => false, 'text' => $why];
        }
        $url = home_url('/.well-known/agent-client/client.json');
        $r = wp_remote_get($url, ['timeout' => 8, 'redirection' => 0, 'headers' => ['accept' => 'application/json']]);
        if (is_wp_error($r)) {
            return ['ok' => false, 'text' => 'Your site could not reach itself at ' . $url . ' (' . $r->get_error_message() . '). Some hosts block that: open the address in a browser to check it by hand.'];
        }
        $code = (int) wp_remote_retrieve_response_code($r);
        $doc = json_decode((string) wp_remote_retrieve_body($r), true);
        if ($code !== 200 || !is_array($doc)) {
            return ['ok' => false, 'text' => "The address $url answered $code instead of the description of your shop. A cache or security plugin, or the server, is answering in its place: exclude /.well-known/agent-client/, /agent/ and /mcp from it."];
        }
        $want = Plugin::origin() . '/.well-known/agent-client/client.json';
        if (($doc['client_id'] ?? null) !== $want) {
            return ['ok' => false, 'text' => 'Your shop describes itself as ' . (is_string($doc['client_id'] ?? null) ? $doc['client_id'] : '?') . " but it should be $want. Check the site address in Settings > General."];
        }
        if (!str_starts_with(strtolower((string) wp_remote_retrieve_header($r, 'content-type')), 'application/json')) {
            return ['ok' => false, 'text' => 'The description of your shop is not served as JSON: something is changing the answer on its way out.'];
        }
        return ['ok' => true, 'text' => 'Your shop answers as it should. Providers can find it, and customers can connect their agent from My account.'];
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
        $checked = isset($_GET['checked']) ? get_transient('xac_wc_checked') : null;
        if (is_array($checked)) {
            echo '<div class="notice inline ' . ($checked['ok'] ? 'notice-success' : 'notice-error') . '"><p>' . esc_html($checked['text']) . '</p></div>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:1em 0"><input type="hidden" name="action" value="xac_wc_check">';
        wp_nonce_field('xac_wc_check');
        echo '<button type="submit" class="button">Check my shop</button> <span class="description">Nothing to set up: the defaults below work. This only checks that your shop answers from outside.</span></form>';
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
        self::drafts($s, $box);
        submit_button();
        echo '</form></div>';
    }

    /** The drafts for version 0.2. All off at first: a shop that leaves them alone is a site of v0.1. */
    private static function drafts(array $s, \Closure $box): void
    {
        $pick = static function (string $name, string $now, array $choices): void {
            foreach ($choices as $value => $label) {
                printf('<label style="display:block"><input type="radio" name="%s" value="%s"%s> %s</label>', esc_attr($name), esc_attr($value), checked($now, (string) $value, false), esc_html($label));
            }
        };
        $speaks = implode(' and ', Plugin::problem() ? ['0.1'] : Plugin::kit()->versions);
        echo '<h2>Newer features (version 0.2, optional)</h2>';
        echo '<p>All off at first: your shop then works as version 0.1, with every provider. Each one below is a draft of version 0.2 and works only with providers that have it; with the others nothing changes. Agents connected before keep working as they did. Your shop now speaks version <strong>' . esc_html($speaks) . '</strong>.</p>';

        echo '<h3>A passkey signature for each request</h3><p>The customer approves a request with their passkey, and your shop checks that signature itself instead of taking the word of the provider.</p>';
        $pick('proofs', (string) $s['proofs'], ['' => 'Off', 'requested' => 'Check it when the provider sends one', 'required' => 'Require it: agents of providers without it get your order updates, but cannot ask for anything']);

        echo '<h3>Proofs your shop gives</h3>';
        $box('receipts', '1', !empty($s['receipts']), 'A signed receipt for each request your shop carried out or turned down, when the provider asks for one');
        $box('notices', '1', !empty($s['notices']), 'Confirm with a signed answer when a provider says a customer disconnected, and say whether a request in progress was stopped');
        echo '<p>Signing what your shop says to an agent:</p>';
        $pick('sign', (string) $s['sign'], ['' => 'Off', 'sign' => 'Sign each message', 'promise' => 'Sign each message, and promise it: providers then turn down a message that is not signed']);

        echo '<h3>Answers without waiting</h3>';
        $box('bell', '1', !empty($s['bell']), 'Let providers tell your shop the moment an agent answered');
        echo '<p class="description" style="margin:0 0 .6em 1.7em">With it on, a reply is noted on the order as it arrives. With it off, replies show on the customer’s account page, and your shop looks for the answer to a question by itself: a minute after you ask, then less and less often, up to once an hour.</p>';

        echo '<h3>What your shop may start with an agent</h3><p>Published as a list that every customer can read. Each kind stays off for a customer until they turn it on at their provider, and you send nothing they did not allow.</p>';
        $box('playbook[inform]', '1', !empty($s['playbook']['inform']), 'Order updates, as a kind the customer can turn on and off');
        echo '<p class="description" style="margin:0 0 .6em 1.7em">Mind this one: with it on, a customer whose provider has version 0.2 is notified of your order updates only after turning them on there; until then the updates wait in their agent’s inbox without a notice. Leave it off and updates keep arriving as they do today.</p>';
        $box('playbook[ask]', '1', !empty($s['playbook']['ask']), 'Ask for a phone number for the courier of one order (button in the order screen; kept 14 days at most)');
        $box('playbook[offer]', '1', !empty($s['playbook']['offer']), 'When an order is delayed, offer to keep waiting or to cancel (button in the order screen)');
        if (!empty($s['playbook']['offer']) && !ShopPlaybook::offers($s)) {
            echo '<p class="description" style="margin:0 0 .6em 1.7em;color:#b32d2e">Not in use: it needs "Ask you to cancel their own order" above.</p>';
        } else {
            echo '<p class="description" style="margin:0 0 .6em 1.7em">Needs "Ask you to cancel their own order" above.</p>';
        }
        if (!$s['actions']) {
            echo '<p class="description" style="color:#b32d2e">With no request allowed above, the passkey signature, the receipts and this list are not in use.</p>';
        }
    }
}
