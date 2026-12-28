<?php
/** The "Your agent" page in My account. */
declare(strict_types=1);

namespace Xac\Wp;

use Xac\Connections;
use Xac\Util;
use Xac\XacError;

defined('ABSPATH') || exit;

final class Account
{
    public const SLUG = 'connect-agent';

    public static function endpoint(): void
    {
        add_rewrite_endpoint(self::SLUG, EP_ROOT | EP_PAGES);
    }

    public static function hooks(): void
    {
        add_action('init', [self::class, 'endpoint']);
        add_filter('woocommerce_get_query_vars', static fn (array $v) => $v + [self::SLUG => self::SLUG]);
        add_filter('woocommerce_account_menu_items', static function (array $items): array {
            $logout = $items['customer-logout'] ?? null;
            unset($items['customer-logout']);
            $items[self::SLUG] = __('Your agent', 'connect-agent-for-woocommerce');
            return $logout ? $items + ['customer-logout' => $logout] : $items;
        });
        add_filter('woocommerce_endpoint_' . self::SLUG . '_title', static fn () => __('Your agent', 'connect-agent-for-woocommerce'));
        add_action('woocommerce_account_' . self::SLUG . '_endpoint', [self::class, 'show']);
    }

    private static function nonce(): string
    {
        return '<input type="hidden" name="_xac" value="' . esc_attr(wp_create_nonce('xac_wc_form')) . '">';
    }

    public static function show(): void
    {
        $account = (string) get_current_user_id();
        $kit = Plugin::kit();
        $held = $kit->connections->ofAccount($account);
        $suspended = $held ? Connections::suspended($held['value']) : null;
        if ($held && !$suspended) {
            echo '<p>' . esc_html__('Connected agent:', 'connect-agent-for-woocommerce') . ' <strong>@' . esc_html($held['value']['handle']) . '</strong></p>';
            echo '<p>' . esc_html__('Order updates reach your agent. Anything it wants to do here, you approve first at your provider.', 'connect-agent-for-woocommerce') . '</p>';
            self::notices((int) $account, $held['value'], $kit);
            echo '<form method="post" action="/agent/disconnect">' . self::nonce() . '<button type="submit" class="woocommerce-button button wp-element-button">' . esc_html__('Disconnect', 'connect-agent-for-woocommerce') . '</button></form>';
            self::messages($account);
            return;
        }
        if ($suspended) {
            echo '<p>' . esc_html__('The connection to your agent has ended. Connect it again.', 'connect-agent-for-woocommerce') . '</p>';
        } else {
            echo '<p>' . esc_html__('Connect your own AI agent. It gets your order updates, and it asks you before it does anything.', 'connect-agent-for-woocommerce') . '</p>';
        }
        wp_enqueue_script('xac-connect-agent', plugins_url('assets/connect-agent.js', XAC_WC_FILE), [], XAC_WC_VERSION, true);
        echo '<connect-agent action="/agent/connect">' . self::nonce();
        foreach ($kit->providers() as $p) {
            echo '<data value="' . esc_attr($p['issuer']) . '">' . esc_html($p['name'] . (empty($p['paid']) ? '' : ' (paid placement)')) . '</data>';
        }
        echo '</connect-agent>';
        // Without scripts the same form, written out.
        echo '<noscript><form method="post" action="/agent/connect">' . self::nonce() . '<p><label>Your agent’s address <input name="handle" required maxlength="320" placeholder="@name.provider.example"></label></p><button type="submit" class="button">Connect Agent</button></form></noscript>';
    }

    /** What the person should know about this connection. Shown until they connect again or disconnect. */
    private static function notices(int $user, array $v, \Xac\Kit $kit): void
    {
        $notes = get_user_meta($user, '_xac_wc_notice', true);
        $notes = is_array($notes) ? $notes : [];
        $say = static fn (string $text) => print('<p class="woocommerce-info">' . esc_html($text) . '</p>');
        if (in_array('address', $notes, true)) { // [proposal 0013, 6]
            $say(sprintf(__('You connected @%s here before, and another agent was behind that address then. We treat this one as new: nothing of the one before passed to it. If you did not change your agent or your provider yourself, somebody else may have the address now: disconnect it.', 'connect-agent-for-woocommerce'), $v['handle']));
        }
        if (in_array('key', $notes, true)) { // [proposal 0001, 5]
            $say(__('This connection approves requests with another passkey than the one before. If you did not connect again yourself, disconnect it.', 'connect-agent-for-woocommerce'));
        }
        if (in_array('proof', $notes, true)) { // [proposal 0001, 4]
            $say(__('Your agent gets your order updates. It cannot ask for anything here: this shop takes requests only with a passkey signature for each one, and your provider did not give a passkey for it. That needs another provider.', 'connect-agent-for-woocommerce'));
        }
        if ($kit->playbook && \Xac\Versions::allows($v, 'playbook') && in_array('agent:act', $v['scopes'], true)) { // [proposal 0007, 3]
            $say(__('This shop may also send your agent a question or a proposal about one of your orders. Each kind is off until you turn it on at your provider, and nothing here depends on it.', 'connect-agent-for-woocommerce'));
        } elseif (count($kit->versions) > 1 && ($v['version'] ?? '0.1') === '0.1') { // [proposal 0013, 3]
            $say(__('Everything works as before. This shop now also speaks a newer version: to use it, disconnect and connect your agent again, if your provider has it too.', 'connect-agent-for-woocommerce'));
        }
    }

    private static function messages(string $account): void
    {
        $sent = get_user_meta((int) $account, '_xac_wc_messages', true);
        if (!is_array($sent) || !$sent) {
            return;
        }
        echo '<h3>' . esc_html__('Messages to your agent', 'connect-agent-for-woocommerce') . '</h3><ul>';
        $started = microtime(true); // the whole page waits 3 seconds for the provider at most
        foreach (array_reverse($sent) as $m) {
            echo '<li>' . esc_html($m['text']);
                try {
                    foreach (Plugin::kit()->inbox->replies($account, $m['id'], max(0.0, 3 - (microtime(true) - $started)))['replies'] as $r) {
                        // Text from a stranger: shown as text, with nothing hidden.
                        echo '<blockquote>' . ($r['ai'] ? '<small>' . esc_html__('Written by AI', 'connect-agent-for-woocommerce') . '</small><br>' : '') . nl2br(esc_html(Util::visible($r['text']))) . '</blockquote>';
                    }
                } catch (XacError) { // the provider is out of reach: the message still shows
                    $now = Plugin::kit()->connections->ofAccount($account);
                    if ($now && empty($now['value']['suspended']) && $now['value']['maintainAt'] <= time() && !wp_next_scheduled('xac_wc_renew')) {
                        wp_schedule_single_event(time(), 'xac_wc_renew'); // its token ran out
                    }
                }
            echo '</li>';
        }
        echo '</ul>';
    }
}
