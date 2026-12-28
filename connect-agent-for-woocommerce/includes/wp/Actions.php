<?php
/**
 * What a connected agent may ask for. The provider sends a call only after the customer approved it there.
 * None of these moves money or does something that cannot be undone.
 */
declare(strict_types=1);

namespace Xac\Wp;

use Xac\ActionRefused;

defined('ABSPATH') || exit;

final class ShopActions
{
    public const ALL = ['order_status', 'add_order_note', 'request_cancellation'];

    private static function order(string $id, string $account): \WC_Order
    {
        $order = wc_get_order((int) $id);
        if (!$order instanceof \WC_Order || (int) $account < 1 || $order->get_customer_id() !== (int) $account || !isset(wc_get_order_statuses()['wc-' . $order->get_status()]) || $order->get_status() === 'checkout-draft') {
            throw new ActionRefused('There is no such order on this account.');
        }
        return $order;
    }

    /** A customer can be their own provider, so an approval is no limit: at most 5 writes a day on one order. */
    private static function limit(\WC_Order $order): void
    {
        $day = gmdate('Y-m-d');
        $used = (array) $order->get_meta('_xac_wc_writes');
        $n = ($used['day'] ?? '') === $day ? (int) $used['n'] : 0;
        if ($n >= 5) {
            throw new ActionRefused('Too many requests on this order today. Write to the shop directly.');
        }
        $order->update_meta_data('_xac_wc_writes', ['day' => $day, 'n' => $n + 1]);
        $order->save();
    }

    private static function oneLine(string $text): string
    {
        return esc_html(\Xac\Util::visible(preg_replace('/\s+/u', ' ', $text) ?? ''));
    }

    public static function enabled(array $names): array
    {
        $id = ['type' => 'string', 'pattern' => '^[0-9]{1,12}$', 'description' => 'The number of the order'];
        $text = ['type' => 'string', 'minLength' => 1, 'maxLength' => 500];
        $all = [
            'order_status' => ['description' => 'Tells the status, date, items and total of one of your orders. Changes nothing.',
                'inputSchema' => ['type' => 'object', 'properties' => ['order_id' => $id], 'required' => ['order_id'], 'additionalProperties' => false],
                'run' => static function (array $args, array $context): string {
                    $o = self::order($args['order_id'], $context['account']);
                    $items = array_map(static fn ($i) => $i->get_quantity() . ' × ' . $i->get_name(), array_values($o->get_items()));
                    $total = html_entity_decode(wp_strip_all_tags($o->get_formatted_order_total()), ENT_QUOTES, 'UTF-8');
                    return sprintf("Order %s: %s. Placed %s. %s. Total %s.", $o->get_order_number(), wc_get_order_status_name($o->get_status()), $o->get_date_created()?->date('Y-m-d') ?? '', implode(', ', $items), $total);
                }],
            'add_order_note' => ['description' => 'Adds a note for the shop to one of your orders, for example about delivery. It does not change the order.',
                'inputSchema' => ['type' => 'object', 'properties' => ['order_id' => $id, 'note' => $text], 'required' => ['order_id', 'note'], 'additionalProperties' => false],
                'run' => static function (array $args, array $context): string {
                    $o = self::order($args['order_id'], $context['account']);
                    self::limit($o);
                    $o->add_order_note('From the customer’s agent: ' . self::oneLine($args['note']));
                    do_action('xac_wc_customer_request', $o, 'note', $args['note']);
                    return 'The shop now has your note on order ' . $o->get_order_number() . '.';
                }],
            'request_cancellation' => ['description' => 'Asks the shop to cancel one of your orders. It does not cancel it: the shop decides.',
                'inputSchema' => ['type' => 'object', 'properties' => ['order_id' => $id, 'reason' => $text], 'required' => ['order_id'], 'additionalProperties' => false],
                'run' => static function (array $args, array $context): string {
                    $o = self::order($args['order_id'], $context['account']);
                    if ($o->has_status(['cancelled', 'refunded', 'completed', 'failed'])) {
                        throw new ActionRefused('This order can no longer be cancelled. Its status is ' . wc_get_order_status_name($o->get_status()) . '.');
                    }
                    if ($o->get_meta('_xac_wc_cancel_asked')) {
                        return 'The shop already has your request to cancel order ' . $o->get_order_number() . '. The order is not cancelled yet.';
                    }
                    self::limit($o);
                    $o->update_meta_data('_xac_wc_cancel_asked', time());
                    $o->save();
                    $reason = isset($args['reason']) ? ' Reason: ' . self::oneLine($args['reason']) : '';
                    $o->add_order_note('The customer asks to CANCEL this order (sent by their agent).' . $reason);
                    do_action('xac_wc_customer_request', $o, 'cancellation', $args['reason'] ?? '');
                    wp_mail(get_option('admin_email'), sprintf('Order %s: the customer asks to cancel', $o->get_order_number()), "The customer asks to cancel this order.\n\n" . $o->get_edit_order_url());
                    return 'The shop received your request to cancel order ' . $o->get_order_number() . '. The order is not cancelled yet.';
                }],
        ];
        return array_intersect_key($all, array_flip($names));
    }
}
