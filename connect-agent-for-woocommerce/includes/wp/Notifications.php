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
    private const LOOK = 'xac_wc_look';
    /** Replies to one message that are noted on its order. */
    private const NOTES = 10;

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
        add_action(self::HOOK, [self::class, 'send'], 10, 5);
        add_action(self::LOOK, [self::class, 'look'], 10, 4);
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
            as_enqueue_async_action(self::HOOK, [$user, $text, Util::uuid(), 1, $order->get_id()], self::GROUP);
        }
    }

    /** $order: the order it is about, or 0. Under 0.2, with the playbook's news on, it goes as an `inform` [proposal 0007]. */
    public static function send(int $user, string $text, string $messageId, int $attempt, int $order = 0): void
    {
        if (!self::connected($user)) {
            return;
        }
        try {
            $kit = Plugin::kit();
            $held = $kit->connections->ofAccount((string) $user);
            // Only where the provider says it reads moves, on a connection of 0.2. Everywhere else, the message of v0.1.
            $asMove = $order && $held && $kit->playbook && \Xac\Playbook::entry($kit->playbook, 'inform', ShopPlaybook::NEWS) && $kit->inbox->moveProblem($held) === null;
            $sent = $asMove ? $kit->inbox->move((string) $user, 'inform', ['category' => ShopPlaybook::NEWS, 'subject' => (string) $order, 'text' => $text, 'messageId' => $messageId])
                : $kit->inbox->send((string) $user, $text, $messageId);
        } catch (XacError $e) {
            if (in_array($e->code_, ['unknown', 'busy', 'unavailable'], true) && $attempt < 6) {
                as_schedule_single_action(time() + max($e->retryAfter, 30 * (2 ** $attempt)), self::HOOK, [$user, $text, $messageId, $attempt + 1, $order], self::GROUP);
                return;
            }
            throw $e; // Action Scheduler records it
        }
        self::remember($user, ['id' => $sent['id'], 'text' => $text, 'at' => time()] + ($order ? ['order' => $order] : []));
    }

    /** The last 10 messages to the agent of this customer, for the page in My account. */
    public static function remember(int $user, array $message): void
    {
        $list = get_user_meta($user, '_xac_wc_messages', true);
        $list = is_array($list) ? $list : [];
        $list[] = $message;
        update_user_meta($user, '_xac_wc_messages', array_slice($list, -10));
    }

    /**
     * A question was sent [proposal 0007]: the shop looks for what the customer lent by itself, whether or not a
     * provider rings. A ring may be lost, a provider may have no bell, and the shop may leave its own off [0009, 5].
     * $until: when the question ends. The first look comes after a minute, each later one after twice as long, up to an hour.
     * The scheduler is given a hash of $id, not $id: the provider chose that name, of any length and with any bytes.
     */
    public static function watch(int $user, string $id, int $until, int $wait = 60): void
    {
        if (time() + $wait < $until) {
            as_schedule_single_action(time() + $wait, self::LOOK, [$user, hash('sha256', $id), $until, $wait], self::GROUP);
        }
    }

    /**
     * One look of watch(). It stops when the datum is there, when the message is no longer among those of this
     * connection, and when the question ends. $key: the hash of the message's id, as watch() gave it.
     */
    public static function look(int $user, string $key, int $until, int $wait): void
    {
        $id = null;
        $list = get_user_meta($user, '_xac_wc_messages', true);
        foreach (is_array($list) ? $list : [] as $m) {
            if (is_string($m['id'] ?? null) && hash_equals($key, hash('sha256', $m['id'])) && empty($m['given'])) {
                $id = $m['id'];
            }
        }
        if ($id === null || time() >= $until || !self::connected($user)) {
            return;
        }
        try {
            // Inbox keeps the interval of v0.1 between two requests [7.2]: a look that comes too early asks nobody.
            $view = Plugin::kit()->inbox->replies((string) $user, $id);
            self::updated(['account' => (string) $user, 'id' => $id] + $view);
            if (!empty($view['given']) || !empty($view['done'])) {
                return;
            }
        } catch (XacError $e) {
            if (in_array($e->code_, ['no_such_task', 'not_connected', 'reconnect'], true)) {
                return;
            }
            // The provider is out of reach: the next look asks again.
        } catch (\Throwable $e) {
            // Something of the shop's own failed, such as its database for a moment. The looks go on, no more often
            // than before, and Action Scheduler records this one as failed.
            self::watch($user, $id, $until, min($wait * 2, HOUR_IN_SECONDS));
            throw $e;
        }
        self::watch($user, $id, $until, min($wait * 2, HOUR_IN_SECONDS));
    }

    /**
     * The provider rang, and the message has something new [proposal 0009]: the shop hears of a reply at once, as a
     * private note on the order. The text is from a stranger: it is written out as text, with nothing hidden. Also
     * called with what a look of the shop's own found (look()): a note is written once, whoever brings it.
     */
    public static function updated(array $news): void
    {
        $user = (int) $news['account'];
        $list = get_user_meta($user, '_xac_wc_messages', true);
        foreach (is_array($list) ? $list : [] as $n => $m) {
            if (($m['id'] ?? null) !== $news['id'] || empty($m['order'])) {
                continue;
            }
            $order = wc_get_order((int) $m['order']);
            if (!$order || $order->get_customer_id() !== $user) {
                return;
            }
            // The provider decides how many replies a look shows, and how often they change. A slot for each note,
            // taken in the store, where two requests cannot take the same one: no more than NOTES for one message.
            $store = new DbStore();
            $slot = static fn (string $name): bool => $store->create('noted', Util::sha256(Util::json([$user, $news['id'], $name])), [], null, time() + 35 * DAY_IN_SECONDS);
            $noted = (array) ($m['noted'] ?? []);
            foreach ($news['replies'] as $r) {
                $mark = hash('sha256', $r['id'] . "\n" . $r['text']);
                if (in_array($mark, $noted, true)) {
                    continue;
                }
                $free = false;
                for ($k = count($noted); $k < self::NOTES && !$free; $k++) {
                    $free = $slot("note $k");
                }
                if (!$free) {
                    if ($slot('full')) {
                        $order->add_order_note('The customer’s agent sent more replies to this message. They are not noted here: ask the customer directly.');
                    }
                    break;
                }
                // add_order_note() takes text as a form sends it, and removes backslashes: slashed, it is kept as written.
                $order->add_order_note(wp_slash(sprintf('Reply from the customer’s agent%s: %s', $r['ai'] ? ' (written by AI)' : '', esc_html(Util::visible(mb_substr($r['text'], 0, 2000))))));
                $noted[] = $mark;
            }
            if (!empty($news['given']) && empty($m['given']) && $slot('given')) {
                $order->add_order_note('The customer lent what you asked for through their agent. It shows in the Connect Agent box of this order until its time ends.');
            }
            if (!empty($news['given'])) {
                $list[$n]['given'] = true;
            }
            $list[$n]['noted'] = array_slice($noted, 0, self::NOTES);
            update_user_meta($user, '_xac_wc_messages', $list);
            return;
        }
    }
}
