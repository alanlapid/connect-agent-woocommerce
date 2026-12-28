<?php
/** One connection for each agent, keyed on (iss, sub) and linked to one account of the site [6.4]. */
declare(strict_types=1);

namespace Xac;

final class Connections
{
    private const DAY = 86400;

    public function __construct(private readonly Store $store)
    {
    }

    public static function id(string $iss, string $sub): string
    {
        return Util::sha256(Util::json([$iss, $sub]));
    }

    /** Suspended, or without any sign of life from the provider for 30 days [8.3]. */
    public static function suspended(array $v): ?string
    {
        return $v['suspended'] ?? (Util::now() - $v['refreshedAt'] > 30 * self::DAY ? 'stale' : null);
    }

    public function get(string $id): ?array
    {
        $r = $this->store->get('connection', $id);
        return $r ? ['id' => $id] + $r : null;
    }

    private function expire(string $kind, string $id, int $version): bool
    {
        return $this->store->replace($kind, $id, $version, [], null, Util::now() - 1);
    }

    /** @return array|null what was there before */
    private function put(string $kind, string $id, array $value, ?int $at = null): ?array
    {
        for ($n = 0; $n < 20; $n++) {
            $held = $this->store->get($kind, $id);
            if ($held ? $this->store->replace($kind, $id, $held['version'], $value, $at) : $this->store->create($kind, $id, $value, $at)) {
                return $held['value'] ?? null;
            }
        }
        throw new \RuntimeException('a record is changing too often');
    }

    /** The live link of an account. Both records must agree, so a half finished change never links anybody. */
    public function ofAccount(string $account): ?array
    {
        $link = $this->store->get('account', Util::sha256($account));
        $held = $link ? $this->get($link['value']['connection']) : null;
        return $held && $held['value']['account'] === $account ? $held : null;
    }

    /** Changes a connection, unless it ended or was made again meanwhile. */
    public function update(string $id, string $grant, callable $fn): ?array
    {
        for ($n = 0; $n < 20; $n++) {
            $held = $this->get($id);
            if (!$held || $held['value']['grant'] !== $grant) {
                return null;
            }
            $value = $fn($held['value']);
            if ($this->store->replace('connection', $id, $held['version'], $value, empty($value['suspended']) ? $value['maintainAt'] : null)) {
                return $this->get($id);
            }
        }
        throw new \RuntimeException('a connection is changing too often');
    }

    /** Links an agent to an account. Answers the other agent this account had, if any. */
    public function link(array $value): ?array
    {
        $id = self::id($value['iss'], $value['sub']);
        $this->put('connection', $id, $value, $value['maintainAt']);
        $before = $this->put('account', Util::sha256($value['account']), ['connection' => $id]);
        $other = $before && $before['connection'] !== $id ? $this->get($before['connection']) : null;
        return $other && $other['value']['account'] === $value['account'] ? $other : null;
    }

    /** Forgets a connection if it is still the same grant. Answers what it held at the end, or null. */
    public function forget(array $held): ?array
    {
        $ended = null;
        for ($n = 0; $ended === null; $n++) {
            if ($n === 20) {
                throw new \RuntimeException('a connection is changing too often');
            }
            $now = $this->get($held['id']);
            if (!$now || $now['value']['grant'] !== $held['value']['grant']) {
                return null;
            }
            if ($this->expire('connection', $held['id'], $now['version'])) {
                $ended = $now['value'];
            }
        }
        $account = Util::sha256($held['value']['account']);
        $link = $this->store->get('account', $account);
        if ($link && $link['value']['connection'] === $held['id']) {
            $this->expire('account', $account, $link['version']);
        }
        return $ended;
    }
}
