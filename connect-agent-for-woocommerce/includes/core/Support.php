<?php
/** xAgentConnect v0.1, website side, in PHP. No WordPress in includes/core. [n.n] = section of the specification. */
declare(strict_types=1);

namespace Xac;

/** `code_` is for programs, the message can be shown to a person. */
final class XacError extends \RuntimeException
{
    public function __construct(public readonly string $code_, string $message, public readonly int $status = 400, public readonly int $retryAfter = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function unavailable(string $message = 'That is not possible at the moment. Try again shortly.', int $retryAfter = 10, ?\Throwable $previous = null): self
    {
        return new self('unavailable', $message, 503, $retryAfter, $previous);
    }
}

/** Where connections, sign-ins, used call tokens and approved calls are kept. Every write must be atomic. */
interface Store
{
    /** @return array{value: array, version: int}|null never an expired record */
    public function get(string $kind, string $id): ?array;
    /** false if the id exists */
    public function create(string $kind, string $id, array $value, ?int $at = null, ?int $expiresAt = null): bool;
    /** compare and swap */
    public function replace(string $kind, string $id, int $version, array $value, ?int $at = null, ?int $expiresAt = null): bool;
    /** reads and deletes: one caller gets it */
    public function take(string $kind, string $id): ?array;
    /** @return list<array{id: string, value: array, version: int}> those whose `at` is <= before, oldest first */
    public function due(string $kind, int $before, int $limit): array;
}

final class Util
{
    /** Only tests set it. */
    public static ?int $now = null;

    /** The time in seconds. Everything in includes/core asks here, so that a test can say what time it is. */
    public static function now(): int
    {
        return self::$now ?? time();
    }

    public static function b64(string $v): string
    {
        return rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    }

    public static function unb64(string $v): string
    {
        $d = preg_match('/^[A-Za-z0-9_-]*$/D', $v) ? base64_decode(strtr($v, '-_', '+/'), true) : false;
        if ($d === false) {
            throw new \InvalidArgumentException('not base64url');
        }
        return $d;
    }

    public static function sha256(string $v): string
    {
        return self::b64(hash('sha256', $v, true));
    }

    public static function random(int $bytes = 32): string
    {
        return self::b64(random_bytes($bytes));
    }

    public static function uuid(?string $seed = null): string
    {
        $b = $seed === null ? random_bytes(16) : substr(hash('sha256', $seed, true), 0, 16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    public static function json(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Text with control, bidirectional and invisible characters written out, so that it hides nothing. Not yet HTML-escaped. */
    public static function visible(string $v): string
    {
        if (!mb_check_encoding($v, 'UTF-8')) {
            $v = mb_convert_encoding($v, 'UTF-8', 'UTF-8');
        }
        return preg_replace_callback('/(?![ \n])[\p{C}\p{Z}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0000}-\x{E0FFF}]/u', static fn ($m) => sprintf('\\u{%x}', mb_ord($m[0], 'UTF-8')), $v) ?? '';
    }
}
