<?php
/**
 * What the agent's owner lent to this site [proposal 0007, 7], one record for each connection. It is deleted when its
 * time ends and when the connection ends: Connections does that at once, and tick() finds what was left behind.
 */
declare(strict_types=1);

namespace Xac;

final class Lent
{
    public const META = 'agent_lent_datum';
    private const CHECK = 12 * 3600; // half a day between two looks, so that no more than a day passes between two requests to the provider
    /** A store never returns an expired record, so it outlives its values: tick() has to find it to overwrite them. */
    private const GRACE = 30 * 86400;

    public function __construct(private readonly Store $store, private readonly Connections $connections)
    {
    }

    private function live(string $id, string $grant): bool
    {
        $c = $this->connections->get($id);
        return $c && $c['value']['grant'] === $grant && empty($c['value']['suspended']);
    }

    private static function alive(array $items): array
    {
        return array_values(array_filter($items, static fn (array $x) => $x['keepUntil'] > Util::now()));
    }

    private function change(string $id, string $grant, callable $fn): void
    {
        for ($n = 0; $n < 20; $n++) {
            $held = $this->store->get('lent', $id);
            if ($held && $held['value']['grant'] !== $grant && !$this->live($id, $grant)) {
                return; // what is there belongs to a later grant
            }
            $items = self::alive($fn($held && $held['value']['grant'] === $grant ? self::alive($held['value']['items']) : []));
            if (!$items) {
                if (!$held || $this->connections->dropLent($id)) {
                    return;
                }
                continue;
            }
            $ends = array_column($items, 'keepUntil');
            $at = min(Util::now() + self::CHECK, ...$ends);
            $expires = max($ends) + self::GRACE;
            $value = ['grant' => $grant, 'items' => $items];
            if ($held ? $this->store->replace('lent', $id, $held['version'], $value, $at, $expires) : $this->store->create('lent', $id, $value, $at, $expires)) {
                return;
            }
        }
        throw new \RuntimeException('a record is changing too often');
    }

    /** An RFC 3339 time with a zone, in seconds, or null. */
    public static function time(mixed $v): ?int
    {
        if (!is_string($v) || !preg_match('/^\d{4}-\d\d-\d\d[Tt]\d\d:\d\d:\d\d(\.\d{1,9})?([Zz]|[+-]\d\d:\d\d)$/D', $v)) {
            return null;
        }
        $t = strtotime($v);
        return $t === false ? null : $t;
    }

    /**
     * Until when what an Artifact lends may be kept, if it answers what this site asked, or null: then nothing is kept.
     * $asked: ['operation', 'revision', 'datum' (the entry of the playbook), 'keepUntil']. $v: the member agent_lent_datum.
     */
    public static function until(array $asked, mixed $v): ?int
    {
        if (!is_array($v) || array_is_list($v)) {
            return null;
        }
        $datum = match ($v['form'] ?? null) { 'less' => $asked['datum']['less'] ?? null, 'full' => $asked['datum'], default => null };
        if (!is_array($datum) || ($v['operation_id'] ?? null) !== $asked['operation'] || !Playbook::whole($v['revision'] ?? null, 1, 1000000) || (int) $v['revision'] !== $asked['revision']
            || ($v['datum'] ?? null) !== $asked['datum']['name'] || !array_key_exists('value', $v) || Playbook::valueProblem($datum, $v['value']) !== null) {
            return null;
        }
        $theirs = self::time($v['keep_until'] ?? null);
        if ($theirs === null) {
            return null;
        }
        $until = min($asked['keepUntil'], $theirs); // the shorter of what was asked and what was given
        return $until > Util::now() ? $until : null;
    }

    /** Keeps what an Artifact lends, if it answers what this site asked. $asked: as for until(), with 'category' and 'subject'. */
    public function keep(array $held, array $asked, array $artifact): bool
    {
        $v = $artifact['metadata'][self::META] ?? null;
        $until = self::until($asked, $v);
        if ($until === null) {
            return false;
        }
        $id = $held['id'];
        $grant = $held['value']['grant'];
        $item = ['operationId' => $asked['operation'], 'category' => $asked['category'], 'subject' => $asked['subject'], 'name' => $asked['datum']['name'], 'form' => $v['form'], 'value' => $v['value'], 'keepUntil' => $until];
        $this->change($id, $grant, static fn (array $items) => array_slice(array_merge(array_values(array_filter($items, static fn ($x) => $x['operationId'] !== $item['operationId'] && !($x['name'] === $item['name'] && $x['subject'] === $item['subject']))), [$item]), -50));
        if (!$this->live($id, $grant)) {
            $this->connections->dropLent($id, $grant); // it ended meanwhile
        }
        return true;
    }

    /** What is lent now for an account. */
    public function of(string $account): array
    {
        $c = $this->connections->ofAccount($account);
        if (!$c || !empty($c['value']['suspended'])) {
            return [];
        }
        $held = $this->store->get('lent', $c['id']);
        return $held && $held['value']['grant'] === $c['value']['grant'] ? self::alive($held['value']['items']) : [];
    }

    /** You no longer need it: deletes one, or all of them. */
    public function forget(string $account, ?string $operationId = null): void
    {
        $c = $this->connections->ofAccount($account);
        if ($c) {
            $this->change($c['id'], $c['value']['grant'], static fn (array $items) => $operationId === null ? [] : array_filter($items, static fn ($x) => $x['operationId'] !== $operationId));
        }
    }

    /** Deletes what is over. $refresh asks the provider at least once a day whether the connection still stands. */
    public function tick(int $limit, callable $refresh, callable $log): void
    {
        foreach ($this->store->due('lent', Util::now(), $limit) as ['id' => $id, 'value' => $value]) {
            try {
                $this->change($id, $value['grant'], static fn (array $items) => $items);
                $c = $this->connections->get($id);
                if ($c && $c['value']['grant'] === $value['grant'] && empty($c['value']['suspended']) && Util::now() - $c['value']['refreshedAt'] >= self::CHECK) {
                    $c = $refresh($c);
                }
                if (!$c || $c['value']['grant'] !== $value['grant'] || !empty($c['value']['suspended'])) {
                    $this->connections->dropLent($id, $value['grant']);
                }
            } catch (\Throwable $e) {
                $log('lent: ' . $e->getMessage()); // the provider is out of reach: what is over is gone already, the rest is looked at again
            }
        }
    }
}
