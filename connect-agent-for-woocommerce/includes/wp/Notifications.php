<?php
/** Order updates for the connected agent, sent in the background and repeated with the same messageId. */
declare(strict_types=1);

namespace Xac\Wp;

use Xac\Connections;
use Xac\Util;
use Xac\XacError;

defined('ABSPATH') || exit;

final class Notifications
{
    private const HOOK = 'xac_wc_send';
    private const GROUP = 'connect-agent';

    public static function hooks(): void
    {
        add_action('woocommerce_order_status_changed', static function ($id, $from, $to, $order): void {
            if (in_array($to, Plugin::settings()['statuses'], true)) {
                self::queue($order, sprintf('Order %s at %s is now: %s.', $order->get_order_number(), self::shop(), wc_get_order_status_name($to)));
            }
        }, 10, 4);
        add_action('woocommerce_new_customer_note', static function (array $data): void {
            $order = wc_get_order($data['order_id'] ?? 0);
            if ($order && Plugin::settings()['notes']) {
                $note = trim(wp_strip_all_tags((string) ($data['customer_note'] ?? '')));
                self::queue($order, mb_substr(sprintf('%s wrote about order %s: %s', self::shop(), $order->get_order_number(), $note), 0, 4000));
            }
        });
        add_action(self::HOOK, [self::class, 'send'], 10, 4);
    }

    private static function shop(): string
    {
        return wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
    }

    private static function connected(int $user): bool
    {
        $held = Plugin::kit()->connections->ofAccount((string) $user);
        return $held && !Connections::suspended($held['value']);
    }

    private static function queue(\WC_Order $order, string $text): void
    {
        $user = $order->get_customer_id();
        if ($user && self::connected($user)) {
            as_enqueue_async_action(self::HOOK, [$user, $text, Util::uuid(), 1], self::GROUP);
        }
    }

    public static function send(int $user, string $text, string $messageId, int $attempt): void
    {
        if (!self::connected($user)) {
            return;
        }
        try {
            $sent = Plugin::kit()->inbox->send((string) $user, $text, $messageId);
        } catch (XacError $e) {
            if (in_array($e->code_, ['unknown', 'busy', 'unavailable'], true) && $attempt < 6) {
                as_schedule_single_action(time() + max($e->retryAfter, 30 * (2 ** $attempt)), self::HOOK, [$user, $text, $messageId, $attempt + 1], self::GROUP);
                return;
            }
            throw $e; // Action Scheduler records it
        }
        $list = get_user_meta($user, '_xac_wc_messages', true);
        $list = is_array($list) ? $list : [];
        $list[] = ['id' => $sent['id'], 'text' => $text, 'at' => time()];
        update_user_meta($user, '_xac_wc_messages', array_slice($list, -10));
    }
}
