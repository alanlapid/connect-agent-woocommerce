<?php
/**
 * What a provider tells this site, at one address (agent_events_url): Security Event Tokens (RFC 8417) in the body of a
 * POST [proposal 0009, 3]. Two kinds, both drafts for v0.2. The doorbell [0009]: a Task has something new, and the site
 * asks at once with GetTask. It carries no content, and polling goes on as before. And the end of a connection [0003].
 */
declare(strict_types=1);

namespace Xac;

final class Events
{
    public const TASK_UPDATED = 'urn:agent-handle:event:task-updated';
    public const TYPE = '#^application/secevent\+jwt\s*(;|$)#i';
    private const SKEW = 30;
    /** The oldest token that is read, in seconds [0003, 5; 0009, 4]. */
    private const OLDEST = 90;
    /** Events of one connection that are taken in a minute. A reply or a lent datum is one ring. */
    private const MOST = 60;

    /** $bell: does it take rings? $endings: what takes the end of a connection, if anything does. */
    public function __construct(private readonly Store $store, private readonly Connections $connections, private readonly Trust $trust, private readonly string $clientId, private readonly bool $bell, private readonly ?Endings $endings)
    {
    }

    /** The identifiers of the events that this site takes, for its metadata. */
    public function accepted(): array
    {
        return array_merge($this->bell ? [self::TASK_UPDATED] : [], $this->endings ? [Endings::EVENT] : []);
    }

    private function count(string $who): void
    {
        $id = Util::sha256(Util::json([$who, intdiv(Util::now(), 60)]));
        for ($n = 0; $n < 20; $n++) {
            $held = $this->store->get('rings', $id);
            $seen = ($held['value']['n'] ?? 0) + 1;
            if ($seen > self::MOST) {
                throw XacError::unavailable('Too many events from one connection.', 60);
            }
            if ($held ? $this->store->replace('rings', $id, $held['version'], ['n' => $seen], null, Util::now() + 120) : $this->store->create('rings', $id, ['n' => $seen], null, Util::now() + 120)) {
                return;
            }
        }
        throw XacError::unavailable();
    }

    /**
     * Used up only after the signature, so that nobody but the signer can spend a jti; and counted only after that, so
     * that whoever repeats an event does not use up what the provider may send. One over the limit was not taken: it may come again.
     */
    private function spend(array $c, string $who): bool
    {
        $jti = Util::sha256(Util::json([$c['iss'], $c['jti']]));
        if (!$this->store->create('jti', $jti, [], null, $c['iat'] + self::OLDEST + self::SKEW + 1)) {
            return false;
        }
        try {
            $this->count($who);
        } catch (\Throwable $e) {
            $this->store->take('jti', $jti);
            throw $e;
        }
        return true;
    }

    /**
     * Whose event is this, and about what? ['held', 'task'] or ['held', 'notice'], or null for every reason alike. Throws
     * if that cannot be worked out now, or if this connection sends too often: only its own provider, whose signature was checked, learns that.
     */
    public function authenticate(?string $type, string $body): ?array
    {
        if (!preg_match(self::TYPE, $type ?? '')) {
            return null;
        }
        $token = trim($body);
        try {
            ['header' => $h, 'claims' => $c] = Jose::decode($token);
        } catch (\Throwable) {
            return null;
        }
        $s = Util::now();
        $text = static fn ($v) => is_string($v) && $v !== '';
        // typ keeps this apart from every other token that the same key signs, such as a call.
        if (($h['typ'] ?? null) !== 'secevent+jwt' || ($h['alg'] ?? null) !== 'ES256' || array_key_exists('crit', $h) || !$text($h['kid'] ?? null) || !$text($c['iss'] ?? null) || !$text($c['sub'] ?? null) || !$text($c['jti'] ?? null) || ($c['aud'] ?? null) !== $this->clientId) {
            return null;
        }
        if (!is_int($c['iat'] ?? null) || $c['iat'] > $s + self::SKEW || $c['iat'] < $s - self::OLDEST) {
            return null;
        }
        $events = $c['events'] ?? null;
        if (!is_array($events) || count($events) !== 1 || array_is_list($events)) {
            return null;
        }
        $kind = (string) array_key_first($events);
        if ($kind === Endings::EVENT && $this->endings) {
            $notice = Endings::read($events[$kind]);
            $held = $notice ? $this->endings->find($c['iss'], $c['sub'], $notice['connection']) : null;
            // Live, suspended, ended or replaced: whichever it is, only that one, and only with the keys pinned for it.
            if (!$held || !Jose::verifiedBy($token, $this->trust->keysFor($held, $h['kid'])) || !$this->spend($c, 'end ' . $held['id'])) {
                return null;
            }
            return ['held' => $held, 'notice' => $notice + ['jti' => $c['jti']]];
        }
        $task = is_array($events[$kind]) ? ($events[$kind]['task'] ?? null) : null;
        if ($kind !== self::TASK_UPDATED || !$this->bell || !$text($task) || strlen($task) > 200) {
            return null;
        }
        $held = $this->connections->get(Connections::id($c['iss'], $c['sub']));
        // v0.1 fixes how often a site may ask: under it, nothing makes this site ask sooner.
        if (!$held || !Versions::allows($held['value'], 'bell') || Connections::suspended($held['value']) || !Jose::verifiedBy($token, $this->trust->keysFor($held, $h['kid']))) {
            return null;
        }
        // Only the agent that the account shows now makes this site look: one that the account replaced by another
        // is still on record until the hourly task ends it, and must not ring for its successor. As for a call [8.3].
        $still = $this->connections->ofAccount($held['value']['account']);
        if (!$still || $still['id'] !== $held['id'] || $still['value']['grant'] !== $held['value']['grant']) {
            return null;
        }
        return $this->spend($c, $held['id']) ? ['held' => $held, 'task' => $task] : null;
    }
}
