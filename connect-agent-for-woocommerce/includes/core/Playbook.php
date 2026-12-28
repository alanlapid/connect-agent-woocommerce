<?php
/** The playbook of a site [proposal 0007, 4]: what it may start with a connected agent. Everything in it is the site's own claim. */
declare(strict_types=1);

namespace Xac;

final class Playbook
{
    public const VERSION = '1';
    public const MAX = 16384;
    /** What code holds a site to, whatever its playbook says. */
    public const DAYS = 14;
    public const KEEP_DAYS = 30;
    public const IF_IGNORED = ['nothing_changes', 'site_decides'];
    private const KINDS = ['inform', 'ask', 'propose'];

    /** One line of at most so many characters, without control characters or line separators. */
    public static function line(mixed $v, int $max): bool
    {
        return is_string($v) && mb_check_encoding($v, 'UTF-8') && trim($v) !== '' && preg_match('/\S/u', $v) === 1 && mb_strlen($v, 'UTF-8') <= $max && preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $v) === 0;
    }

    /** A whole number that JSON keeps exactly, within limits. 20.0 is 20, as for every reader of JSON. */
    public static function whole(mixed $v, int|float $from, int|float $to): bool
    {
        if (is_float($v)) {
            if (!is_finite($v) || floor($v) !== $v || abs($v) > 9007199254740991) {
                return false;
            }
            $v = (int) $v;
        }
        return is_int($v) && abs($v) <= 9007199254740991 && $v >= $from && $v <= $to;
    }

    private static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    /** Are there more than n levels of objects and arrays? */
    public static function deeper(mixed $v, int $n): bool
    {
        if ($v instanceof \stdClass) {
            $v = get_object_vars($v);
        }
        if (!is_array($v)) {
            return false;
        }
        if ($n === 0) {
            return true;
        }
        foreach ($v as $x) {
            if (self::deeper($x, $n - 1)) {
                return true;
            }
        }
        return false;
    }

    public static function isCategory(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[a-z0-9_]{1,40}$/D', $v) === 1;
    }

    public static function isDatumName(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[a-z0-9_-]{1,40}$/D', $v) === 1;
    }

    public static function isTool(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $v) === 1;
    }

    public static function isSubject(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $v) === 1;
    }

    public static function isSummary(mixed $v): bool
    {
        return self::line($v, 200);
    }

    /** What is wrong with the kind of a datum, or null. */
    private static function kindProblem(mixed $d): ?string
    {
        if (!self::isObject($d) || !self::line($d['label'] ?? null, 80)) {
            return 'a datum needs a label of at most 80 characters';
        }
        $type = $d['type'] ?? null;
        if ($type === 'text') {
            return !array_key_exists('max_length', $d) || self::whole($d['max_length'], 1, 200) ? null : 'max_length goes from 1 to 200';
        }
        if ($type === 'integer') {
            foreach (['minimum', 'maximum'] as $k) {
                if (array_key_exists($k, $d) && !self::whole($d[$k], -9007199254740991, 9007199254740991)) {
                    return 'minimum and maximum are whole numbers';
                }
            }
            return isset($d['minimum'], $d['maximum']) && $d['minimum'] > $d['maximum'] ? 'minimum and maximum are whole numbers' : null;
        }
        if ($type === 'choice') {
            $c = $d['choices'] ?? null;
            $ok = is_array($c) && array_is_list($c) && count($c) >= 2 && count($c) <= 12;
            foreach ($ok ? $c : [] as $x) {
                $ok = $ok && self::line($x, 60);
            }
            return $ok && count(array_unique($c)) === count($c) ? null : 'choices has 2 to 12 different texts of at most 60 characters';
        }
        return in_array($type, ['date', 'time', 'email', 'tel', 'boolean'], true) ? null : 'the type of a datum is text, integer, boolean, date, time, email, tel or choice';
    }

    /** What is wrong with a value for this kind of datum, or null. */
    public static function valueProblem(array $d, mixed $v): ?string
    {
        $type = $d['type'] ?? null;
        if ($type === 'integer') {
            return self::whole($v, $d['minimum'] ?? -9007199254740991, $d['maximum'] ?? 9007199254740991) ? null : 'a whole number within the limits is expected';
        }
        if ($type === 'boolean') {
            return is_bool($v) ? null : 'yes or no is expected';
        }
        if (!is_string($v)) {
            return 'a text is expected';
        }
        if ($type === 'text') {
            $max = (int) ($d['max_length'] ?? 200);
            return self::line($v, $max) ? null : "one line of at most $max characters is expected";
        }
        if ($type === 'choice') {
            return in_array($v, $d['choices'] ?? [], true) ? null : 'one of the choices is expected';
        }
        if ($type === 'email') {
            return strlen($v) <= 254 && preg_match('/^[A-Za-z0-9_.!#$%&\'*+\/=?^`{|}~-]{1,64}@([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/Di', $v) === 1 ? null : 'an email address such as ana@mail.example is expected';
        }
        if ($type === 'tel') {
            return preg_match('/^\+[1-9][0-9]{6,14}$/D', $v) === 1 ? null : 'a phone number with + and its country, without spaces, such as +34600000000, is expected';
        }
        if ($type === 'time') {
            return preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D', $v) === 1 ? null : 'a time such as 20:30 is expected';
        }
        $ok = $type === 'date' && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $v, $m) === 1 && (int) $m[2] >= 1 && (int) $m[2] <= 12 && (int) $m[3] >= 1
            && (int) $m[3] <= cal_days_in_month_safe((int) $m[2], (int) $m[1]);
        return $ok ? null : 'a date such as 2027-01-31 is expected';
    }

    private static function entryProblem(array $e): ?string
    {
        if (!self::isCategory($e['category'] ?? null)) {
            return 'category has 1 to 40 lower case letters, digits or _';
        }
        if (!self::line($e['title'] ?? null, 80)) {
            return 'title is one line of at most 80 characters';
        }
        if (array_key_exists('limits', $e)) {
            $l = $e['limits'];
            $ok = self::isObject($l);
            foreach (['pending', 'per_day', 'max_days'] as $k) {
                $ok = $ok && (!array_key_exists($k, $l) || self::whole($l[$k], 1, 1000));
            }
            if (!$ok) {
                return 'limits holds pending, per_day and max_days, whole numbers from 1';
            }
        }
        if ($e['move'] === 'propose') {
            if (!self::line($e['reason'] ?? null, 200)) {
                return 'reason says in one line of at most 200 characters why the person gets it';
            }
            $t = $e['tools'] ?? null;
            $ok = is_array($t) && array_is_list($t) && count($t) > 0 && count($t) <= 10;
            foreach ($ok ? $t : [] as $x) {
                $ok = $ok && self::isTool($x);
            }
            return $ok && count(array_unique($t)) === count($t) ? null : 'tools names 1 to 10 of your actions';
        }
        if ($e['move'] === 'ask') {
            if (!self::line($e['purpose'] ?? null, 200) || !self::line($e['benefit'] ?? null, 200)) {
                return 'purpose and benefit are lines of at most 200 characters';
            }
            if (!self::whole($e['max_keep_days'] ?? null, 1, self::KEEP_DAYS)) {
                return 'max_keep_days goes from 1 to ' . self::KEEP_DAYS;
            }
            if (!self::isObject($e['datum'] ?? null) || !self::isDatumName($e['datum']['name'] ?? null)) {
                return 'datum.name has 1 to 40 lower case letters, digits, _ or -';
            }
            return self::kindProblem($e['datum']) ?? (array_key_exists('less', $e['datum']) ? self::kindProblem($e['datum']['less']) : null);
        }
        return null;
    }

    /** What is wrong with a playbook, or null. A move that is not known here is no error: it is never offered to anybody. */
    public static function problem(mixed $doc, string $clientId): ?string
    {
        if (!self::isObject($doc)) {
            return 'a playbook is a JSON object';
        }
        if (self::deeper($doc, 16)) {
            return 'it has more than 16 levels';
        }
        if (($doc['playbook_version'] ?? null) !== self::VERSION) {
            return 'playbook_version is "1"';
        }
        if (($doc['client_id'] ?? null) !== $clientId) {
            return 'client_id is not the one of this site';
        }
        if (!self::isCategory($doc['sector'] ?? null)) {
            return 'sector has 1 to 40 lower case letters, digits or _';
        }
        if (!self::line($doc['objective'] ?? null, 280)) {
            return 'objective is one line of at most 280 characters';
        }
        $moves = $doc['moves'] ?? null;
        if (!is_array($moves) || !array_is_list($moves) || !$moves || count($moves) > 20 || array_filter($moves, static fn ($e) => !self::isObject($e))) {
            return 'moves is a list of 1 to 20 objects';
        }
        $seen = [];
        foreach ($moves as $i => $e) {
            if (!in_array($e['move'] ?? null, self::KINDS, true)) {
                continue;
            }
            $problem = self::entryProblem($e);
            if ($problem) {
                return "moves[$i]: $problem";
            }
            $key = $e['move'] . ':' . $e['category'];
            if (isset($seen[$key])) {
                return "moves[$i]: {$e['move']} twice for the same category";
            }
            $seen[$key] = true;
        }
        return strlen(Util::json($doc)) > self::MAX ? 'it is larger than 16 KB' : null;
    }

    /** The moves of a good playbook that this version knows. */
    public static function known(array $doc): array
    {
        return array_values(array_filter($doc['moves'], static fn ($e) => in_array($e['move'] ?? null, self::KINDS, true)));
    }

    /** The entry of a kind and a category, or null. */
    public static function entry(array $doc, string $kind, mixed $category): ?array
    {
        foreach ($doc['moves'] as $e) {
            if (($e['move'] ?? null) === $kind && ($e['category'] ?? null) === $category) {
                return $e;
            }
        }
        return null;
    }
}

/** Days of a month, without the calendar extension. */
function cal_days_in_month_safe(int $month, int $year): int
{
    return $month === 2 ? (($year % 4 === 0 && $year % 100 !== 0) || $year % 400 === 0 ? 29 : 28) : (in_array($month, [4, 6, 9, 11], true) ? 30 : 31);
}
