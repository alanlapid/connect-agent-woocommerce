<?php
/**
 * What this shop may start with a connected agent [proposal 0007, a draft]: news about an order, one question, one
 * proposal. The words are fixed here, so that every customer reads the same before turning one on at their provider.
 */
declare(strict_types=1);

namespace Xac\Wp;

defined('ABSPATH') || exit;

final class ShopPlaybook
{
    public const NEWS = 'order_status';
    public const PHONE = 'delivery_phone';
    public const DELAY = 'order_delay';
    /** The two actions a proposal about a delay offers. Both must be on for it. */
    public const DELAY_TOOLS = ['keep_order', 'request_cancellation'];

    /** Can the proposal about a delay be made with these settings? */
    public static function offers(array $s): bool
    {
        return !empty($s['playbook']['offer']) && in_array('request_cancellation', $s['actions'], true);
    }

    /** The playbook for these settings, without client_id, or null if no move is on or the shop has no actions. */
    public static function document(array $s): ?array
    {
        $on = $s['playbook'] ?? [];
        $moves = [];
        if (!empty($on['inform'])) {
            $moves[] = ['move' => 'inform', 'category' => self::NEWS, 'title' => 'News about an order you have: its status, and notes from the shop', 'limits' => ['per_day' => 10]];
        }
        if (!empty($on['ask'])) {
            $moves[] = ['move' => 'ask', 'category' => self::PHONE, 'title' => 'Ask for a phone number for the delivery of an order you have',
                'purpose' => 'So that the courier can call you about the delivery of that order', 'benefit' => 'The delivery does not fail because nobody could reach you',
                'datum' => ['name' => 'tel', 'label' => 'A phone number for the courier', 'type' => 'tel'], 'max_keep_days' => 14, 'limits' => ['pending' => 1, 'per_day' => 2, 'max_days' => 7]];
        }
        if (self::offers($s)) {
            $moves[] = ['move' => 'propose', 'category' => self::DELAY, 'title' => 'When an order you have is delayed: keep waiting for it, or ask the shop to cancel it',
                'reason' => 'You have an order with us and it will take longer than we said', 'tools' => self::DELAY_TOOLS, 'limits' => ['pending' => 1, 'per_day' => 2, 'max_days' => 7]];
        }
        if (!$moves || !$s['actions']) {
            return null;
        }
        return ['sector' => 'retail', 'objective' => 'Keep customers informed about their orders and settle delays with them.', 'moves' => $moves];
    }
}
