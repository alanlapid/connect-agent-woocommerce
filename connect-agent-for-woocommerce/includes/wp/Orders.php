<?php
/**
 * On the order screen: what the shop may start with the customer's agent [proposal 0007, a draft]. One question (a phone
 * number for the delivery) and one proposal (a delayed order: wait, or ask to cancel). The customer decides both at
 * their provider, and the shop is not told what they do with them: only an approved action or a lent datum arrives.
 */
declare(strict_types=1);

namespace Xac\Wp;

use Xac\Connections;
use Xac\Playbook;
use Xac\Util;
use Xac\XacError;

defined('ABSPATH') || exit;

final class Orders
{
    private const ASK = 'xac_wc_ask_phone';
    private const OFFER = 'xac_wc_offer_delay';

    public static function hooks(): void
    {
        add_filter('woocommerce_order_actions', [self::class, 'actions'], 20, 2);
        add_action('woocommerce_order_action_' . self::ASK, [self::class, 'ask']);
        add_action('woocommerce_order_action_' . self::OFFER, [self::class, 'offer']);
        add_action('add_meta_boxes', [self::class, 'box'], 30);
    }

    /** Which moves can be sent about this order now: [kind => entry]. Asks nobody. */
    private static function open(?\WC_Order $order): array
    {
        $kit = Plugin::kit();
        $user = $order ? $order->get_customer_id() : 0;
        $held = $user ? $kit->connections->ofAccount((string) $user) : null;
        if (!$kit->playbook || !$held || Connections::suspended($held['value']) || ($held['value']['version'] ?? '0.1') !== '0.2' || !in_array('agent:act', $held['value']['scopes'], true)) {
            return [];
        }
        return array_filter(['ask' => Playbook::entry($kit->playbook, 'ask', ShopPlaybook::PHONE), 'propose' => Playbook::entry($kit->playbook, 'propose', ShopPlaybook::DELAY)]);
    }

    public static function actions(mixed $actions, mixed $order = null): array
    {
        $actions = is_array($actions) ? $actions : [];
        try {
            $open = self::open($order instanceof \WC_Order ? $order : null);
        } catch (\Throwable) {
            return $actions;
        }
        return $actions + (isset($open['ask']) ? [self::ASK => 'Connect Agent: ask the customer’s agent for a phone number for the delivery'] : [])
            + (isset($open['propose']) ? [self::OFFER => 'Connect Agent: this order is delayed, propose to wait or to cancel'] : []);
    }

    /** One operation for each order and kind; each sending is a new revision, which replaces the one before [0007, 6]. */
    private static function start(\WC_Order $order, string $kind, string $name, callable $build): void
    {
        $user = $order->get_customer_id();
        if (!current_user_can('edit_shop_orders') || !$user || !isset(self::open($order)[$kind])) {
            $order->add_order_note('Connect Agent: nothing was sent. The customer has no agent connected that takes this.');
            return;
        }
        $ops = (array) $order->get_meta('_xac_wc_ops');
        $revision = (int) ($ops[$name] ?? 0) + 1;
        $ops[$name] = $revision;
        $order->update_meta_data('_xac_wc_ops', $ops);
        $order->save();
        try {
            $o = $build();
            $sent = Plugin::kit()->inbox->move((string) $user, $kind, ['operationId' => "$name-" . $order->get_id(), 'revision' => $revision, 'subject' => (string) $order->get_id(), 'messageId' => Util::uuid()] + $o);
            Notifications::remember($user, ['id' => $sent['id'], 'text' => $o['text'], 'at' => time(), 'order' => $order->get_id()]);
            if ($kind === 'ask') {
                try {
                    Notifications::watch($user, $sent['id'], (int) $o['expires']);
                } catch (\Throwable $e) { // the question went out all the same: the note below must say so
                    error_log('[xagentconnect] watch: ' . $e->getMessage()); // phpcs:ignore
                }
            }
            $order->add_order_note($sent['understood'] ? 'Connect Agent: sent to the customer’s agent. The customer decides at their provider; you are told only if they agree.' : 'Connect Agent: sent, but the customer’s provider did not say that it read it as a question or a proposal. It shows there as a message.');
        } catch (XacError $e) {
            $order->add_order_note('Connect Agent: nothing was sent. ' . esc_html($e->getMessage()));
        } catch (\Throwable $e) {
            error_log('[xagentconnect] order action: ' . $e->getMessage()); // phpcs:ignore
            $order->add_order_note('Connect Agent: that did not work. Nothing may have been sent. Try again later.');
        }
    }

    private static function shop(): string
    {
        return wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
    }

    public static function ask(\WC_Order $order): void
    {
        self::start($order, 'ask', 'phone', static function () use ($order): array {
            $summary = sprintf('A phone number for the courier who delivers order %s.', $order->get_order_number());
            return ['category' => ShopPlaybook::PHONE, 'summary' => $summary, 'text' => self::shop() . ': ' . $summary . ' We keep it until the delivery, 14 days at most.',
                'keepUntil' => time() + 14 * DAY_IN_SECONDS - 60, 'expires' => time() + 7 * DAY_IN_SECONDS - 60];
        });
    }

    public static function offer(\WC_Order $order): void
    {
        self::start($order, 'propose', 'delay', static function () use ($order): array {
            $id = ['order_id' => (string) $order->get_id()];
            $summary = sprintf('Order %s is delayed. Keep waiting for it, or ask us to cancel it.', $order->get_order_number());
            return ['category' => ShopPlaybook::DELAY, 'summary' => $summary, 'text' => self::shop() . ': ' . $summary . ' If you do nothing, the order stays as it is.',
                'options' => [['action' => 'keep_order', 'args' => $id], ['action' => 'request_cancellation', 'args' => $id]], 'ifIgnored' => 'nothing_changes', 'expires' => time() + 7 * DAY_IN_SECONDS - 60];
        });
    }

    public static function box(): void
    {
        $screens = ['shop_order'];
        if (function_exists('wc_get_page_screen_id')) {
            $screens[] = wc_get_page_screen_id('shop-order');
        }
        foreach (array_unique($screens) as $screen) {
            add_meta_box('xac-wc-order', 'Connect Agent', [self::class, 'show'], $screen, 'side', 'default');
        }
    }

    public static function show(mixed $post): void
    {
        $order = $post instanceof \WC_Order ? $post : wc_get_order($post instanceof \WP_Post ? $post->ID : 0);
        $user = $order ? $order->get_customer_id() : 0;
        $kit = Plugin::kit();
        $held = $user ? $kit->connections->ofAccount((string) $user) : null;
        if (!$held || Connections::suspended($held['value'])) {
            echo '<p>' . esc_html($user ? 'This customer has no agent connected.' : 'This order has no customer account, so no agent.') . '</p>';
            return;
        }
        echo '<p>The customer’s agent: <strong>@' . esc_html($held['value']['handle']) . '</strong></p>';
        $lent = array_values(array_filter($kit->lent->of((string) $user), static fn (array $x) => $x['subject'] === (string) $order->get_id()));
        foreach ($lent as $x) {
            // Lent for this order and for a time. It is shown from where it is kept, and is gone when that time ends.
            echo '<p><strong>' . esc_html($x['name'] === 'tel' ? 'Phone for the delivery' : $x['name']) . ':</strong> ' . esc_html(Util::visible((string) (is_bool($x['value']) ? ($x['value'] ? 'yes' : 'no') : $x['value'])))
                . '<br><small>Lent by the customer until ' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $x['keepUntil'])) . '. Do not copy it elsewhere.</small></p>';
        }
        if (self::open($order)) {
            echo '<p><small>In “Order actions” you can ask this agent for a delivery phone number, or propose what to do about a delay, if you turned those on in WooCommerce &gt; Connect Agent.</small></p>';
        } elseif ($kit->playbook) {
            echo '<p><small>Questions and proposals need a connection made after you turned them on, at a provider that takes them. This customer would have to connect their agent again.</small></p>';
        }
    }
}
