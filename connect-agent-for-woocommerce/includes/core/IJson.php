<?php
/**
 * JSON that two readers understand alike (RFC 7493), and its one canonical form (RFC 8785): what proposal 0011 signs and
 * how the statement of proposal 0001 is read. Objects are stdClass here, so that {} and [] stay apart.
 */
declare(strict_types=1);

namespace Xac;

final class IJson
{
    private const SAFE = 9007199254740991;

    /** A whole number that not every reader keeps exactly. What counts is the value, not how it is written. */
    private static function inexactNumber(mixed $v): bool
    {
        if (is_int($v)) {
            return abs($v) > self::SAFE;
        }
        return is_float($v) && (!is_finite($v) || (floor($v) === $v && abs($v) > self::SAFE));
    }

    /** Is there, anywhere in it, an integer beyond 2^53 - 1? */
    public static function inexact(mixed $v): bool
    {
        if ($v instanceof \stdClass) {
            $v = get_object_vars($v);
        }
        if (!is_array($v)) {
            return self::inexactNumber($v);
        }
        foreach ($v as $x) {
            if (self::inexact($x)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Reads a JSON text. Throws if it is not JSON, if an object has a key twice (which json_decode hides), if a text has
     * a lone surrogate, if an integer is beyond 2^53 - 1, or if there are too many levels.
     */
    public static function parse(string $text, int $levels = 64): mixed
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new \InvalidArgumentException('not UTF-8');
        }
        $value = json_decode($text, false, $levels + 1, JSON_THROW_ON_ERROR);
        if (preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|[{}\[\],:]/s', $text, $m) === false) {
            throw new \InvalidArgumentException('cannot be read');
        }
        $stack = [];
        foreach ($m[0] as $t) {
            $top = count($stack) - 1;
            if ($t === '{') {
                $stack[] = ['keys' => [], 'key' => true];
            } elseif ($t === '[') {
                $stack[] = [];
            } elseif ($t === '}' || $t === ']') {
                array_pop($stack);
            } elseif ($t === ',') {
                if ($top >= 0 && isset($stack[$top]['keys'])) {
                    $stack[$top]['key'] = true;
                }
            } elseif ($t === ':') {
                if ($top >= 0 && isset($stack[$top]['keys'])) {
                    $stack[$top]['key'] = false;
                }
            } elseif ($top >= 0 && isset($stack[$top]['keys']) && $stack[$top]['key']) {
                $k = 'k' . json_decode($t, false, 2, JSON_THROW_ON_ERROR);
                if (isset($stack[$top]['keys'][$k])) {
                    throw new \InvalidArgumentException('an object has the same key twice');
                }
                $stack[$top]['keys'][$k] = true;
            }
        }
        if (self::inexact($value)) {
            throw new \InvalidArgumentException('a number that not everybody reads alike');
        }
        return $value;
    }

    /** A JSON text for one value that is no object and no list, as ECMAScript writes it. */
    private static function scalar(mixed $v): string
    {
        if (is_float($v)) {
            if (!is_finite($v) || (floor($v) === $v && abs($v) > self::SAFE)) {
                throw new \InvalidArgumentException('a number that not everybody reads alike');
            }
            if (floor($v) !== $v) {
                return self::fraction($v);
            }
            $v = (int) $v; // 1000.0 is the integer 1000
        }
        if (is_int($v) && abs($v) > self::SAFE) {
            throw new \InvalidArgumentException('a number beyond 2^53 - 1');
        }
        if (is_string($v) && !mb_check_encoding($v, 'UTF-8')) {
            throw new \InvalidArgumentException('not UTF-8');
        }
        if (!is_string($v) && !is_int($v) && !is_bool($v) && $v !== null) {
            throw new \InvalidArgumentException('not a JSON value');
        }
        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
    }

    /** A number with a fraction, as ECMAScript writes it (Number::toString): the shortest digits that read back the same. */
    private static function fraction(float $v): string
    {
        $old = ini_set('serialize_precision', '-1');
        $text = strtolower(json_encode(abs($v), JSON_THROW_ON_ERROR));
        if ($old !== false) {
            ini_set('serialize_precision', $old);
        }
        [$mantissa, $exponent] = array_pad(explode('e', $text, 2), 2, '0');
        [$whole, $part] = array_pad(explode('.', $mantissa, 2), 2, '');
        $digits = ltrim($whole . $part, '0');
        $n = strlen($whole) + (int) $exponent - (strlen($whole . $part) - strlen($digits)); // the value is 0.digits x 10^n
        $digits = rtrim($digits, '0');
        $k = strlen($digits);
        if ($k <= $n && $n <= 21) {
            $out = $digits . str_repeat('0', $n - $k);
        } elseif ($n > 0 && $n <= 21) {
            $out = substr($digits, 0, $n) . '.' . substr($digits, $n);
        } elseif ($n > -6 && $n <= 0) {
            $out = '0.' . str_repeat('0', -$n) . $digits;
        } else {
            $e = $n - 1;
            $out = $digits[0] . ($k > 1 ? '.' . substr($digits, 1) : '') . 'e' . ($e < 0 ? '-' : '+') . abs($e);
        }
        return ($v < 0 ? '-' : '') . $out;
    }

    private static function members(mixed $v): ?array
    {
        if ($v instanceof \stdClass) {
            return get_object_vars($v);
        }
        return is_array($v) && $v !== [] && !array_is_list($v) ? $v : null;
    }

    /** RFC 8785: the members in the order of their UTF-16 code units. Throws for what it cannot write alike everywhere. */
    public static function canonical(mixed $v, int $levels = 64): string
    {
        if ($levels < 0) {
            throw new \InvalidArgumentException('too many levels');
        }
        $o = self::members($v);
        if ($o !== null) {
            $keys = array_map('strval', array_keys($o));
            usort($keys, static fn (string $a, string $b) => strcmp(mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'), mb_convert_encoding($b, 'UTF-16BE', 'UTF-8')));
            $out = [];
            foreach ($keys as $k) {
                $out[] = self::scalar($k) . ':' . self::canonical($o[$k], $levels - 1);
            }
            return '{' . implode(',', $out) . '}';
        }
        if (is_array($v)) {
            return '[' . implode(',', array_map(static fn ($x) => self::canonical($x, $levels - 1), $v)) . ']';
        }
        return self::scalar($v);
    }

    /**
     * The same text for the same value, whatever the order of the members and however a whole number was written.
     * Fractions are written as PHP writes them: this is for comparing two values read here, not for signing.
     */
    public static function stable(mixed $v): string
    {
        $o = self::members($v);
        if ($o !== null) {
            ksort($o, SORT_STRING);
            $out = [];
            foreach ($o as $k => $x) {
                $out[] = Util::json((string) $k) . ':' . self::stable($x);
            }
            return '{' . implode(',', $out) . '}';
        }
        if (is_array($v)) {
            return '[' . implode(',', array_map(self::stable(...), $v)) . ']';
        }
        if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= self::SAFE) {
            $v = (int) $v;
        }
        return Util::json($v);
    }

    /** What a message says, as proposal 0011 signs it: its parts, and its move if it has one. */
    public static function messageContent(array $parts, mixed $move = null): string
    {
        return self::canonical(['parts' => $parts] + ($move !== null ? ['agent_move' => $move] : []));
    }
}
