<?php
/** Which keys of a provider may sign for a connection [8.3]: pinned by thumbprint, followed through endorsements. */
declare(strict_types=1);

namespace Xac;

final class Trust
{
    private const HOUR = 3600;
    private const COOL = 10;

    public function __construct(private readonly Store $store, private readonly Discovery $discovery, private readonly Http $http, private readonly Connections $connections)
    {
    }

    /** The keys a provider publishes, from a copy no older than maxAge. Never one older than an hour. */
    private function published(string $iss, int $maxAge = self::HOUR): array
    {
        $id = Util::sha256($iss);
        $c = $this->store->get('keys', $id)['value'] ?? null;
        $age = $c ? Util::now() - $c['at'] : PHP_INT_MAX;
        if ($age < min($maxAge, self::HOUR)) {
            return $c;
        }
        // No provider is asked more often than every 10 seconds, whatever calls arrive.
        if (!$this->store->create('asked', $id, [], null, Util::now() + self::COOL)) {
            if ($age < self::HOUR) {
                return $c;
            }
            // Somebody else is fetching them right now: two calls may wait for that, briefly. Unsigned ones reach here too.
            foreach ([0, 1] as $place) {
                $waiting = Util::sha256("$id $place");
                if (!$this->store->create('waiting', $waiting, [], null, Util::now() + 5)) {
                    continue;
                }
                try {
                    for ($n = 0; $n < 20; $n++) {
                        usleep(150000);
                        $c = $this->store->get('keys', $id)['value'] ?? null;
                        if ($c && Util::now() - $c['at'] < self::HOUR) {
                            return $c;
                        }
                    }
                } finally {
                    $this->store->take('waiting', $waiting);
                }
                break;
            }
            throw XacError::unavailable("The provider's keys cannot be read at the moment.");
        }
        try {
            $at = Util::now();
            $meta = $this->discovery->metadata($iss);
            $keys = Jose::providerKeys($this->http->document($meta['jwks_uri'])['keys'] ?? null);
        } catch (\RuntimeException $e) {
            throw XacError::unavailable("The provider's keys cannot be read at the moment.", 10, $e);
        }
        $c = ['at' => $at, 'keys' => $keys, 'endorsements' => array_slice(array_values(array_filter((array) ($meta['agent_key_endorsements'] ?? []), 'is_string')), 0, 100),
            // What the provider says it reads of a playbook [proposal 0007, 5], and whether it rings [0009] and checks message proofs [0011].
            'playbook' => is_array($meta['agent_playbook_versions_supported'] ?? null) && in_array(Playbook::VERSION, $meta['agent_playbook_versions_supported'], true),
            'single' => ($meta['agent_playbook_single_option_supported'] ?? null) === true];
        $held = $this->store->get('keys', $id);
        $held ? $this->store->replace('keys', $id, $held['version'], $c, null, $at + self::HOUR) : $this->store->create('keys', $id, $c, null, $at + self::HOUR);
        return $c;
    }

    private static function marks(array $keys): array
    {
        $m = array_map(static fn ($k) => Jose::thumbprint($k) . ' ' . $k['kid'], $keys);
        sort($m);
        return $m;
    }

    /** reach(), worked out once for each copy of the list and set of pins, not for each call. */
    private function reached(array $value, array $c): array
    {
        if (!$c['endorsements']) {
            return self::reach($value, $c);
        }
        $id = Util::sha256(Util::json([$value['iss'], $c['at'], self::marks($value['pinned'])]));
        $held = $this->store->get('reach', $id);
        if ($held) {
            return $held['value']['keys'];
        }
        $keys = self::reach($value, $c);
        $this->store->create('reach', $id, ['keys' => $keys], null, Util::now() + self::HOUR);
        return $keys;
    }

    /** The published keys that are pinned, or reached from a pinned one through endorsements. */
    private static function reach(array $value, array $c): array
    {
        $known = [];
        foreach ($value['pinned'] as $k) {
            $known[Jose::thumbprint($k)] = $k;
        }
        $queue = array_values($known);
        $links = [];
        foreach ($c['endorsements'] as $jws) {
            try {
                ['header' => $h, 'claims' => $claims] = Jose::decode($jws);
                $next = Jose::signingKeys([$claims['jwk'] ?? null])[0] ?? null;
                if (($h['typ'] ?? null) === 'agent-key+jwt' && ($claims['iss'] ?? null) === $value['iss'] && $next) {
                    $links[] = ['jws' => $jws, 'by' => $h['kid'] ?? null, 'next' => Jose::publicPart($next)];
                }
            } catch (\Throwable) { // not an endorsement
            }
        }
        $work = 1000;
        while ($k = array_shift($queue)) {
            foreach ($links as $l) {
                $t = Jose::thumbprint($l['next']);
                if ($l['by'] !== $k['kid'] || isset($known[$t]) || $work-- <= 0 || !Jose::verifiedBy($l['jws'], [$k])) {
                    continue;
                }
                $known[$t] = $l['next'];
                $queue[] = $l['next'];
            }
        }
        return array_values(array_filter($c['keys'], static fn ($k) => isset($known[Jose::thumbprint($k)])));
    }

    /** Does this provider read the moves of a playbook [0007]? From its metadata, at most 1 hour old. */
    public function takesMoves(string $iss): bool
    {
        return !empty($this->published($iss)['playbook']);
    }

    /** Does it take a proposal with one option [0007, 5]? One that does not say so refuses it. */
    public function takesOne(string $iss): bool
    {
        return !empty($this->published($iss)['single']);
    }

    /** The keys that may verify something of this connection now. They become its pins. */
    public function keysFor(array $held, ?string $kid = null): array
    {
        ['id' => $id, 'value' => $value] = $held;
        $c = $this->published($value['iss']);
        if ($kid !== null && !in_array($kid, array_column($c['keys'], 'kid'), true)) {
            $c = $this->published($value['iss'], self::COOL);
        }
        $keys = $this->reached($value, $c);
        if (!$keys) {
            $c = $this->published($value['iss'], self::COOL);
            $keys = $this->reached($value, $c);
            if (!$keys && Util::now() - $c['at'] >= self::COOL) {
                throw XacError::unavailable("The provider's keys cannot be read at the moment."); // an old copy suspends nobody
            }
        }
        if (self::marks($keys) === self::marks($value['pinned']) || !$c['keys']) {
            return $keys;
        }
        $this->connections->update($id, $value['grant'], static function (array $v) use ($c): array {
            $reached = self::reach($v, $c);
            if ($reached) {
                $v['pinned'] = $reached;
            } else {
                $v['suspended'] = 'keys';
            }
            return $v;
        });
        return $keys;
    }
}
