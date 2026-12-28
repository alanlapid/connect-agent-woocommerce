<?php
/** The arguments of an action, checked here again. Values as json_decode gives them: objects are stdClass. */
declare(strict_types=1);

namespace Xac;

final class Schema
{
    public static function problem(array $s, mixed $v, string $at = 'arguments'): ?string
    {
        if ($s['type'] === 'object') {
            if (!$v instanceof \stdClass) {
                return "$at: expected an object";
            }
            $props = $s['properties'] ?? [];
            $given = get_object_vars($v);
            foreach ($s['required'] ?? [] as $k) {
                if (!array_key_exists($k, $given)) {
                    return "$at: \"$k\" is missing";
                }
            }
            foreach ($given as $k => $x) {
                if (!array_key_exists($k, $props)) {
                    return "$at: there is a member that is not declared";
                }
                if ($p = self::problem($props[$k], $x, "$at.$k")) {
                    return $p;
                }
            }
            return null;
        }
        if ($s['type'] === 'string') {
            if (!is_string($v)) {
                return "$at: expected string";
            }
            $n = mb_strlen($v, 'UTF-8');
            if ($n < ($s['minLength'] ?? 0) || $n > ($s['maxLength'] ?? PHP_INT_MAX)) {
                return "$at: wrong length";
            }
            // \z, not $: a newline at the end must not slip through
            if (isset($s['pattern']) && !preg_match('~' . str_replace(['~', '$'], ['\~', '\z'], $s['pattern']) . '~u', $v)) {
                return "$at: not in the expected format";
            }
            return null;
        }
        if ($s['type'] === 'boolean') {
            return is_bool($v) ? null : "$at: expected boolean";
        }
        return "$at: not supported";
    }
}
