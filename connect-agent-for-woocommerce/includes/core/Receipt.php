<?php
/** What a receipt says ran [proposal 0004, 4]. */
declare(strict_types=1);

namespace Xac;

final class Receipt
{
    public const META = 'com.xagentconnect/receipt';
    public const REQUEST = 'com.xagentconnect/receipt-request';
    public const TYPE = 'execution-1';

    private static function short(mixed $v, int $n): bool
    {
        return is_string($v) && $v !== '' && mb_check_encoding($v, 'UTF-8') && mb_strlen($v, 'UTF-8') <= $n;
    }

    /** Is it plain JSON, at most so many levels deep? Else the site would sign something other than what it said. */
    private static function isJson(mixed $v, int $left): bool
    {
        if ($v === null || is_bool($v) || is_int($v) || (is_float($v) && is_finite($v))) {
            return true;
        }
        if (is_string($v)) {
            return mb_check_encoding($v, 'UTF-8');
        }
        if ($v instanceof \stdClass) {
            $v = get_object_vars($v);
        }
        if (!is_array($v) || $left <= 0) {
            return false;
        }
        foreach ($v as $x) {
            if (!self::isJson($x, $left - 1)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The executed and recipients members, from what the action says took effect. Throws if it is not enough to sign.
     * $what: ['status', 'arguments' (the values it ran with), 'recipients' => [['kind', 'value']], 'reference'?].
     */
    public static function claims(array $what, string $tool, bool $refused, int $at): array
    {
        $status = $what['status'] ?? null;
        if (!in_array($status, $refused ? ['not_done'] : ['done', 'awaiting_confirmation', 'unknown'], true)) {
            throw new \RuntimeException('ran(): that status does not go with this answer');
        }
        $args = $what['arguments'] ?? null;
        if (!($args instanceof \stdClass || is_array($args)) || !self::isJson($args, 32)) {
            throw new \RuntimeException('ran(): arguments must be the values the action ran with');
        }
        $recipients = $what['recipients'] ?? null;
        if (!is_array($recipients) || !array_is_list($recipients) || count($recipients) > 20) {
            throw new \RuntimeException('ran(): recipients is a list of at most 20 [kind, value], empty if there are none');
        }
        $list = [];
        foreach ($recipients as $x) {
            if (!is_array($x) || !self::short($x['kind'] ?? null, 40) || !self::short($x['value'] ?? null, 500)) {
                throw new \RuntimeException('ran(): each recipient has a kind of at most 40 characters and a value of at most 500');
            }
            $list[] = ['kind' => $x['kind'], 'value' => $x['value']];
        }
        if (isset($what['reference']) && !self::short($what['reference'], 200)) {
            throw new \RuntimeException('ran(): reference has at most 200 characters');
        }
        return ['executed' => ['status' => $status, 'at' => $at, 'tool' => $tool, 'arguments' => (object) (array) $args] + (isset($what['reference']) ? ['reference' => $what['reference']] : []), 'recipients' => $list];
    }
}
