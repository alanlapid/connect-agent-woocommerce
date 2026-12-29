<?php
/**
 * The provider says that a connection ended, and the site answers what stopped [proposal 0003, a draft for v0.2].
 * Events decides whether a notice is good. This file does what one asks.
 */
declare(strict_types=1);

namespace Xac;

/**
 * One record for each connection that has an agent_connection: whether it ended, and which of its actions are not
 * settled. The store changes one record at a time, so the end and the start of an action meet here: whichever is
 * written first is seen by the other [0003, 6].
 */
final class Grants
{
    /** How long an ended connection, and the outcome of its actions, can still be asked about: a notice repeats for a day, about actions of the day before its first. */
    public const KEEP = 50 * 3600;
    private const MOST = 500;

    public function __construct(private readonly Store $store)
    {
    }

    /** $v: the value of a connection that has a 'ref'. */
    public static function idOf(array $v): string
    {
        return Util::sha256(Util::json([$v['iss'], $v['sub'], $v['ref']]));
    }

    public function get(string $id): ?array
    {
        return $this->store->get('grant', $id)['value'] ?? null;
    }

    private static function fresh(array $v): array
    {
        return ['iss' => $v['iss'], 'sub' => $v['sub'], 'ref' => $v['ref'], 'grant' => $v['grant'], 'account' => $v['account'], 'handle' => $v['handle'], 'pinned' => $v['pinned'], 'open' => []];
    }

    /** $fn answers the new value, or null to leave it. Answers what counts now. */
    private function change(string $id, ?array $first, callable $fn): ?array
    {
        for ($n = 0; $n < 40; $n++) {
            $held = $this->store->get('grant', $id);
            $old = $held['value'] ?? $first;
            if (!$old) {
                return null;
            }
            $next = $fn($old);
            if ($next === null) {
                return $old;
            }
            $next['open'] = array_filter($next['open'], static fn (array $x) => empty($x['until']) || $x['until'] > Util::now());
            $expires = isset($next['ended']) ? $next['ended'] + self::KEEP : null;
            if ($held ? $this->store->replace('grant', $id, $held['version'], $next, null, $expires) : $this->store->create('grant', $id, $next, null, $expires)) {
                return $next;
            }
        }
        throw new \RuntimeException('the record of a connection is changing too often');
    }

    /** Before the record of an action is made. false: the connection ended, and nothing may start. */
    public function enter(array $v, string $key, string $approvalId): bool
    {
        $ended = false;
        $this->change(self::idOf($v), self::fresh($v), static function (array $g) use (&$ended, $key, $approvalId): ?array {
            $ended = isset($g['ended']);
            if ($ended || isset($g['open'][$key])) {
                return null;
            }
            if (count($g['open']) >= self::MOST) {
                throw XacError::unavailable('Too many actions of this connection are not settled.', 60);
            }
            $g['open'][$key] = ['id' => $approvalId];
            return $g;
        });
        return !$ended;
    }

    /** The action is settled, or waits for the person until some time. */
    public function leave(string $id, string $key, ?int $until = null): void
    {
        $this->change($id, null, static function (array $g) use ($key, $until): ?array {
            if (!isset($g['open'][$key])) {
                return null;
            }
            if ($until) {
                $g['open'][$key]['until'] = $until;
            } else {
                unset($g['open'][$key]);
            }
            return $g;
        });
    }

    /** Final. The keys pinned at this moment are the ones that a later notice is checked with. $v: the value of a connection. */
    public function end(array $v): ?array
    {
        if (!isset($v['ref'])) {
            return null;
        }
        return $this->change(self::idOf($v), self::fresh($v), static fn (array $g) => isset($g['ended']) ? null : ['pinned' => $v['pinned'], 'ended' => Util::now()] + $g);
    }

    public function told(string $id): void
    {
        $this->change($id, null, static fn (array $g) => !empty($g['told']) ? null : ['told' => true] + $g);
    }
}

final class Endings
{
    public const EVENT = 'urn:agent-handle:event:connection-revoked';
    public const ACK = 'agent-revocation-ack+jwt';
    public const STOPPED = ['content' => [['type' => 'text', 'text' => 'Nothing was done: the connection ended.']], 'isError' => true];

    /** $ended: your code hears of the end, fn(array $news): ?bool. false or an exception: the provider is told only "received", and comes again. */
    public function __construct(private readonly Store $store, private readonly Connections $connections, private readonly Grants $grants, private readonly string $clientId, private readonly array $key, private readonly ?\Closure $ended, private readonly \Closure $log)
    {
    }

    private static function text(mixed $v, int $most): bool
    {
        return is_string($v) && $v !== '' && strlen($v) <= $most;
    }

    /** agent_connection of an ID token, or null if there is none that can be used. */
    public static function referenceOf(mixed $v): ?string
    {
        return self::text($v, 256) ? $v : null;
    }

    /** The members of the event, or null. */
    public static function read(mixed $e): ?array
    {
        if (!is_array($e) || ($e !== [] && array_is_list($e)) || !self::text($e['connection'] ?? null, 256) || !self::text($e['revocation_id'] ?? null, 256)) {
            return null;
        }
        $a = $e['approvals'] ?? null;
        if (!is_array($a) || !array_is_list($a) || count($a) > 50 || array_filter($a, static fn ($x) => !is_string($x) || $x === '') || count(array_unique($a)) !== count($a)) {
            return null;
        }
        // When the provider ended it. Not a whole number: not used, and every action without a record counts as one that never arrived.
        return ['connection' => $e['connection'], 'revocationId' => $e['revocation_id'], 'approvals' => $a, 'revokedAt' => is_int($e['revoked_at'] ?? null) ? $e['revoked_at'] : null];
    }

    /** The connection that this provider made for this person under this name, live or ended, or null. */
    public function find(string $iss, string $sub, string $ref): ?array
    {
        $id = Connections::id($iss, $sub);
        $known = $this->grants->get(Grants::idOf(['iss' => $iss, 'sub' => $sub, 'ref' => $ref]));
        $live = $this->connections->get($id);
        $value = isset($known['ended']) ? $known : (($live['value']['ref'] ?? null) === $ref ? $live['value'] : $known);
        return $value ? ['id' => $id, 'value' => $value] : null;
    }

    /**
     * What one action comes to. Final, except "received". $gone: the record of this action may have been deleted by now.
     * Then no record does not mean that it never arrived: the answer is "received", and nothing is stored [0003, 6].
     */
    private function stop(string $key, string $grant, bool $gone = false): string
    {
        for ($n = 0; $n < 20; $n++) {
            $held = $this->store->get('approval', $key);
            if (!$held && $gone) {
                return 'received';
            }
            if (!$held) { // a call that is still on its way finds this, and does not run
                if ($this->store->create('approval', $key, ['what' => null, 'result' => self::STOPPED, 'effect' => 'not_done', 'grant' => $grant], null, Util::now() + Grants::KEEP)) {
                    return 'stopped';
                }
                continue;
            }
            $v = $held['value'];
            if (($v['grant'] ?? null) !== $grant || !isset($v['result'])) {
                return 'received'; // of another connection, or still running, or nobody knows
            }
            if (($v['effect'] ?? null) === 'waiting') {
                if ($this->store->replace('approval', $key, $held['version'], ['effect' => 'not_done'] + $v, null, Util::now() + Grants::KEEP)) {
                    return 'stopped';
                }
                continue;
            }
            return match ($v['effect'] ?? null) { 'done' => 'already_executed', 'not_done' => 'stopped', default => 'received' };
        }
        throw new \RuntimeException('the record of an action is changing too often');
    }

    /** The status of the connection, from those of its actions [0003, 3]. $told: did the site's own code hear of the end? */
    public static function status(array $asked, array $others, bool $told): string
    {
        $all = array_column(array_merge($asked, $others), 'status');
        if (!$told || in_array('received', $all, true)) {
            return 'received';
        }
        return in_array('already_executed', array_column($asked, 'status'), true) ? 'already_executed' : 'stopped';
    }

    /**
     * A notice that Events took: ends that connection and no other, and answers the signed acknowledgement.
     * Repeating it changes nothing. $event: ['held' => ['id', 'value'], 'notice' => read() + ['jti']].
     */
    public function answer(array $event): string
    {
        ['held' => ['id' => $id, 'value' => $value], 'notice' => $notice] = $event;
        // Read again: checking the signature may have moved the pinned keys on, and those are the ones to keep.
        $live = $this->connections->get($id);
        $v = $live && $live['value']['grant'] === $value['grant'] ? $live['value'] : $value;
        $gid = Grants::idOf($v);
        $g = $this->grants->end($v); // from here on no action of it starts
        $this->connections->forget(['id' => $id, 'value' => $v]); // only if it is still that grant
        $this->connections->dropLent($id, $g['grant']); // also if an earlier attempt stopped half way
        $keyOf = static fn (string $a) => Util::sha256(Util::json([$v['iss'], $v['sub'], $a]));
        $asked = array_flip(array_map($keyOf, $notice['approvals']));
        $actions = $others = [];
        // A notice names actions that may have arrived since 24 hours before the end [0003, 5], and the record of one is
        // kept for Grants::KEEP after it finished. A notice that comes later than that asks about records that may be gone.
        $gone = isset($notice['revokedAt']) && Util::now() > $notice['revokedAt'] - 86400 + Grants::KEEP;
        foreach ($notice['approvals'] as $a) {
            $key = $keyOf($a);
            $actions[] = ['approval_id' => $a, 'status' => $this->stop($key, $g['grant'], $gone && !isset($g['open'][$key]))];
        }
        foreach ($g['open'] as $key => $x) {
            if (!isset($asked[$key])) {
                $others[] = ['approval_id' => $x['id'], 'status' => $this->stop((string) $key, $g['grant'])];
            }
        }
        $done = !empty($g['told']);
        if (!$done) { // your code hears of it before the provider is told that everything stopped
            try {
                $newer = $this->connections->ofAccount($g['account']);
                $said = $this->ended ? ($this->ended)(['account' => $g['account'], 'handle' => $g['handle'], 'issuer' => $v['iss'], 'sub' => $v['sub'], 'actions' => array_merge($actions, $others)] + ($newer ? ['reconnected' => true] : [])) : null;
                if ($said !== false) {
                    $this->grants->told($gid);
                    $done = true;
                }
            } catch (\Throwable $e) {
                ($this->log)('ended: ' . $e->getMessage());
            }
        }
        return Jose::sign($this->key, self::ACK, ['iss' => $this->clientId, 'aud' => $v['iss'], 'sub' => $v['sub'], 'iat' => Util::now(), 'jti' => Util::uuid(), 'connection' => $v['ref'],
            'revocation_id' => $notice['revocationId'], 'notice' => $notice['jti'], 'status' => self::status($actions, $others, $done), 'actions' => $actions]);
    }
}
