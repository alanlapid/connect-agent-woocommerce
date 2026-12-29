<?php
/** Writing to the agent and reading the replies the owner authorized: A2A 1.0, two operations [7]. */
declare(strict_types=1);

namespace Xac;

final class Inbox
{
    private const DAY = 86400;

    private const FLOOR = 30;
    private const CEILING = 3600;
    /** After a ring, one look, and no more than one every 2 seconds [proposal 0009, 5]. */
    private const RING = 2;
    /** Looks after a ring that run at a time, for one connection and for the whole site; Tasks that wait for one; and how long one request goes on taking them, in seconds. */
    private const AT_ONCE = 2;
    private const AT_ONCE_SITE = 3;
    private const WAITING = 20;
    private const SHIFT = 20;
    /** Proposal 0007: the move in the metadata of a message, and how a provider says that it read it. */
    private const MOVE = 'agent_move';
    private const STATE = 'agent_move_state';
    /** Proposal 0011: the site's signature over a message. */
    public const PROOF = 'agent_message_proof';
    public const PROOF_TYPE = 'agent-message+jwt';
    public const MESSAGE_1 = 'message-1';

    /**
     * $playbook: the document of this site, or null [0007]. $problemOf: fn(name, args): ?string, what is wrong with a call of
     * one of the site's own actions. $messageKey: the key that signs each message, or null [0011].
     */
    public function __construct(private readonly Store $store, private readonly Connections $connections, private readonly OAuth $oauth, private readonly Http $http,
        private readonly ?Trust $trust = null, private readonly ?array $playbook = null, private readonly ?Lent $lent = null, private readonly ?\Closure $problemOf = null, private readonly string $clientId = '', private readonly ?array $messageKey = null)
    {
    }

    private function mine(string $account): array
    {
        $held = $this->connections->ofAccount($account);
        if (!$held) {
            throw new XacError('not_connected', 'No agent is connected.', 409);
        }
        if (!empty($held['value']['suspended'])) {
            throw self::again();
        }
        return $held;
    }

    private static function again(): XacError
    {
        return new XacError('reconnect', 'The connection to your agent has ended. Connect it again.', 409);
    }

    /** One request, with one refresh after a 401 [7.4]. */
    private function call(array $held, string $method, array $params, ?float $budget = null): array
    {
        $once = function (array $h) use ($method, $params, $budget): array {
            $v = $h['value'];
            $body = Util::json(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => ($v['tenant'] === null ? [] : ['tenant' => $v['tenant']]) + $params]);
            try {
                return $this->http->request($v['inbox'], 'POST', ['content-type' => 'application/json', 'accept' => 'application/json', 'a2a-version' => '1.0', 'authorization' => 'Bearer ' . $v['access']], $body, 262144, $budget ?? 10);
            } catch (\RuntimeException $e) {
                throw new XacError('unknown', 'The provider did not answer.', 502, 0, $e);
            }
        };
        $r = $once($held);
        if ($r['status'] === 401 && $budget !== null) {
            // A page view does not renew tokens: that can take a minute. It asks the maintenance task to, at once.
            // Every five minutes at most: a provider that always answers 401 does not set the task running again and again.
            if (Util::now() - ($held['value']['askedAt'] ?? 0) > 300) {
                $this->connections->update($held['id'], $held['value']['grant'], static fn (array $v) => ['maintainAt' => Util::now(), 'askedAt' => Util::now()] + $v);
            }
            throw XacError::unavailable();
        }
        if ($r['status'] === 401) {
            $held = $this->oauth->refresh($held);
            if (!$held || !empty($held['value']['suspended'])) {
                throw self::again();
            }
            $r = $once($held);
            if ($r['status'] === 401) {
                $this->oauth->suspend($held, 'refused');
                throw self::again();
            }
        }
        if ($r['status'] === 429) {
            throw new XacError('busy', 'The provider asks us to wait.', 503, Http::retryAfter($r['headers']) ?: 30);
        }
        if ($r['status'] >= 500) {
            throw new XacError('unknown', 'The provider cannot be reached at the moment.', 502, Http::retryAfter($r['headers']));
        }
        $code = $r['json']['error']['code'] ?? null;
        if ($r['status'] === 200 && $code === -32001) {
            throw new XacError('no_such_task', 'The provider no longer has that message.', 404);
        }
        if ($r['status'] !== 200 || !is_array($r['json']['result'] ?? null)) {
            throw new XacError('refused', 'The provider refused the request.', 502);
        }
        return $r['json']['result'];
    }

    private static function until(array $task): int
    {
        $t = strtotime((string) ($task['metadata']['agent_reply_until'] ?? ''));
        return $t === false ? Util::now() + 30 * self::DAY : min($t, Util::now() + 31 * self::DAY);
    }

    private static function taskId(array $held, string $id): string
    {
        return Util::sha256(Util::json([$held['id'], $id]));
    }

    /** Sends one message and never waits for a reply. Repeat with the same messageId after `unknown` or `busy`. */
    public function send(string $account, string $text, ?string $messageId = null): array
    {
        return $this->deliver($account, $text, $messageId);
    }

    /** $move: the member agent_move, or null. $asked: what a question asked for, kept with the Task. */
    private function deliver(string $account, string $text, ?string $messageId, ?array $move = null, ?array $asked = null): array
    {
        if (!mb_check_encoding($text, 'UTF-8') || trim($text) === '' || mb_strlen($text, 'UTF-8') > 4000) {
            throw new XacError('bad_message', 'A message has between 1 and 4,000 characters.');
        }
        $messageId ??= Util::uuid();
        $held = $this->mine($account);
        $parts = [['text' => $text]];
        $metadata = $move !== null ? [self::MOVE => $move] : [];
        // Signed for this person and this provider, so that the site cannot deny it and nobody else can write it [0011].
        if ($this->messageKey) {
            try {
                $content = IJson::messageContent($parts, $move);
            } catch (\InvalidArgumentException $e) {
                throw new XacError('bad_message', 'The message has a character or a number that cannot be signed.', 400, 0, $e);
            }
            $metadata[self::PROOF] = Jose::sign($this->messageKey, self::PROOF_TYPE, ['iss' => $this->clientId, 'aud' => $held['value']['iss'], 'sub' => $held['value']['sub'], 'iat' => Util::now(), 'message_id' => $messageId, 'content_sha256' => Util::sha256($content)]);
        }
        $result = $this->call($held, 'SendMessage', ['message' => ['messageId' => $messageId, 'role' => 'ROLE_USER', 'parts' => $parts] + ($metadata ? ['metadata' => $metadata] : []), 'configuration' => ['returnImmediately' => true]]);
        $task = $result['task'] ?? null;
        if (!is_string($task['id'] ?? null) || $task['id'] === '') {
            throw new XacError('refused', "The provider's answer cannot be read.", 502);
        }
        $end = self::until($task);
        $this->store->create('task', self::taskId($held, $task['id']), ['account' => $account, 'done' => false, 'replies' => [], 'every' => self::FLOOR, 'next' => Util::now() + self::FLOOR] + ($asked ? ['asked' => $asked] : []), null, $end + self::DAY);
        return ['id' => $task['id'], 'messageId' => $messageId, 'until' => $end] + ($move !== null ? ['understood' => ($task['metadata'][self::STATE] ?? null) === 'received'] : []);
    }

    // --- the moves of the playbook [proposal 0007, a draft] ---------------------------------------------------

    private static function wrong(string $why): XacError
    {
        return new XacError('bad_move', $why);
    }

    /** A time in the future, no later than so many days from now, as RFC 3339. */
    private static function time(?int $v, string $name, int $days): string
    {
        $t = $v ?? Util::now() + $days * self::DAY;
        if (!($t > Util::now() && $t <= Util::now() + $days * self::DAY + 1)) {
            throw self::wrong("$name is a time in the future, at most $days days from now.");
        }
        return gmdate('Y-m-d\TH:i:s\Z', $t);
    }

    /** May a move be sent on this connection at all? null, or why not: nothing is sent then. */
    public function moveProblem(array $held, bool $single = false): ?XacError
    {
        $v = $held['value'];
        if (!$this->playbook || !$this->trust) {
            return new XacError('not_supported', 'This site has no playbook.', 409);
        }
        if (!in_array('agent:act', $v['scopes'], true)) {
            return new XacError('no_actions', 'This connection was made without actions.', 409);
        }
        // v0.1 says that a site message never creates a proposal, so nothing is even sent on a connection made under it.
        if (!Versions::allows($v, 'playbook')) {
            return new XacError('not_supported', 'This connection was made under a version without playbooks. Nothing was sent. The person has to connect their agent again.', 409);
        }
        if (!$this->trust->takesMoves($v['iss'])) {
            return new XacError('not_supported', "This agent's provider does not read playbooks. Nothing was sent.", 409);
        }
        if ($single && !$this->trust->takesOne($v['iss'])) {
            return new XacError('not_supported', "This agent's provider takes a choice of 2 or 3 actions, and not a single one. Nothing was sent.", 409);
        }
        return null;
    }

    /**
     * Sends one move, and only to a provider that says it reads them: otherwise nothing is sent, and the error has the
     * code "not_supported". `understood` says that the provider read it. Whether the owner allows this, saw it or refused,
     * no answer tells. To repeat after a failure, pass the same messageId, operationId, revision and times.
     *
     * $kind: inform, ask or propose. $o: category, subject, text (the whole message), messageId; for ask and propose also
     * summary, operationId, revision, expires (seconds); for ask keepUntil (seconds); for propose options
     * [['action' => name, 'args' => [...]]] and ifIgnored.
     */
    public function move(string $account, string $kind, array $o): array
    {
        $entry = $this->playbook ? Playbook::entry($this->playbook, $kind, $o['category'] ?? null) : null;
        if (!$entry || !in_array($kind, ['inform', 'ask', 'propose'], true)) {
            throw self::wrong("The playbook has no \"$kind\" with this category.");
        }
        if (!Playbook::isSubject($o['subject'] ?? null)) {
            throw self::wrong('subject names the order or the like: 1 to 64 letters, digits, _ . : or -');
        }
        $move = ['move' => $kind, 'category' => $o['category'], 'subject' => $o['subject']];
        $asked = null;
        $text = $o['text'] ?? ($o['summary'] ?? '');
        if ($kind !== 'inform') {
            $operation = $o['operationId'] ?? Util::uuid();
            $revision = $o['revision'] ?? 1;
            if (!Playbook::isTool($operation) || !is_int($revision) || $revision < 1 || $revision > 1000000) {
                throw self::wrong('operationId has 1 to 64 letters, digits, _ . or -, and revision is a whole number from 1.');
            }
            if (!Playbook::isSummary($o['summary'] ?? null)) {
                throw self::wrong('summary is one line of at most 200 characters.');
            }
            $move += ['operation_id' => $operation, 'revision' => $revision, 'summary' => $o['summary']];
            $days = min(Playbook::DAYS, (int) ($entry['limits']['max_days'] ?? Playbook::DAYS));
            if ($kind === 'ask') {
                $move += ['keep_until' => self::time($o['keepUntil'] ?? null, 'keepUntil', (int) $entry['max_keep_days']), 'expires_at' => self::time($o['expires'] ?? null, 'expires', $days)];
                $asked = ['operation' => $operation, 'revision' => $revision, 'category' => $o['category'], 'subject' => $o['subject'], 'datum' => $entry['datum'], 'keepUntil' => strtotime($move['keep_until'])];
            } else {
                $options = $o['options'] ?? null;
                if (!is_array($options) || !array_is_list($options) || !in_array(count($options), [1, 2, 3], true)) {
                    throw self::wrong('options has 1 to 3 of the actions of this site.');
                }
                $ifIgnored = $o['ifIgnored'] ?? 'nothing_changes';
                if (!in_array($ifIgnored, Playbook::IF_IGNORED, true)) {
                    throw self::wrong('ifIgnored is nothing_changes or site_decides.');
                }
                $list = [];
                foreach ($options as $n => $x) {
                    if (!is_array($x) || !in_array($x['action'] ?? null, $entry['tools'], true)) {
                        throw self::wrong('An option is not one of the tools of this category in the playbook.');
                    }
                    $problem = $this->problemOf ? ($this->problemOf)($x['action'], (array) ($x['args'] ?? [])) : 'this site has no actions';
                    if ($problem) {
                        throw self::wrong("An option does not fit the site's own actions. $problem.");
                    }
                    $list[] = ['option_id' => (string) ($n + 1), 'tool' => $x['action'], 'arguments' => (object) (array) ($x['args'] ?? [])];
                }
                if (count(array_unique(array_map(static fn ($x) => IJson::stable([$x['tool'], $x['arguments']]), $list))) !== count($list)) {
                    throw self::wrong('The options must differ from each other.');
                }
                $move += ['expires_at' => self::time($o['expires'] ?? null, 'expires', $days), 'if_ignored' => $ifIgnored, 'options' => $list];
            }
        }
        return $this->post($account, $text, $o['messageId'] ?? null, $move, $asked);
    }

    /** Takes a question or a proposal back, with all its revisions [0007, 6]. */
    public function withdraw(string $account, string $operationId, string $text = 'We took back what we sent before.', ?string $messageId = null): array
    {
        if (!Playbook::isTool($operationId)) {
            throw self::wrong('operationId is the one that was sent.');
        }
        return $this->post($account, $text, $messageId, ['move' => 'withdraw', 'operation_id' => $operationId], null);
    }

    private function post(string $account, string $text, ?string $messageId, array $move, ?array $asked): array
    {
        $held = $this->mine($account);
        $problem = $this->moveProblem($held, count($move['options'] ?? []) === 1);
        if ($problem) {
            throw $problem;
        }
        return $this->deliver($account, $text, $messageId, $move, $asked) + (isset($move['operation_id']) ? ['operationId' => $move['operation_id']] + (isset($move['revision']) ? ['revision' => $move['revision']] : []) : []);
    }

    // --- reading -------------------------------------------------------------------------------------------

    /**
     * The replies so far: ['replies' => [['id','text','ai']], 'done' => bool], and 'given' for a question: whether the
     * owner lent what was asked. The text is from a stranger. $budget: seconds a page may wait, or null.
     */
    public function replies(string $account, string $id, ?float $budget = null): array
    {
        return $this->look($account, $id, $budget)['view'];
    }

    /** $ring: the provider said that there is news, so the interval does not count [0009, 5]. @return array{view: array, asked: bool} and news, early, lost */
    private function look(string $account, string $id, ?float $budget = null, bool $ring = false): array
    {
        $held = $this->mine($account);
        $key = self::taskId($held, $id);
        $kept = $this->store->get('task', $key);
        $v = $kept['value'] ?? null;
        if (!$v || $v['account'] !== $account) {
            throw new XacError('no_such_task', 'There is no such message.', 404);
        }
        $view = static fn (array $v) => ['replies' => $v['replies'], 'done' => $v['done']] + (isset($v['asked']) ? ['given' => !empty($v['given'])] : []);
        $not = ['view' => $view($v), 'asked' => false];
        // What the provider asked us to wait holds also for a ring.
        if ($v['done'] || Util::now() < ($ring ? ($v['notBefore'] ?? 0) : $v['next']) || ($budget !== null && $budget <= 0)) {
            return $not;
        }
        if ($ring && isset($v['rung']) && microtime(true) - $v['rung'] < self::RING) {
            return $not + ['early' => self::RING - (microtime(true) - $v['rung'])];
        }
        $end = Util::now() + 32 * self::DAY;
        // Claimed before asking, so that two pages opened at once ask only once.
        $claimed = ['claim' => Util::random(12), 'next' => Util::now() + self::FLOOR] + ($ring ? ['rung' => microtime(true)] : []) + $v;
        if (!$this->store->replace('task', $key, $kept['version'], $claimed, null, $end)) {
            return ['view' => $view($claimed), 'asked' => false, 'lost' => true];
        }
        // Written only over our own claim: a later look, after a ring, knows more than this one.
        $keep = function (array $value, int $until) use ($key, $claimed): void {
            for ($n = 0; $n < 5; $n++) {
                $now = $this->store->get('task', $key);
                if (!$now || ($now['value']['claim'] ?? null) !== $claimed['claim'] || $this->store->replace('task', $key, $now['version'], $value, null, $until)) {
                    return;
                }
            }
        };
        try {
            $task = $this->call($held, 'GetTask', ['id' => $id], $budget);
        } catch (XacError $e) {
            if ($e->code_ === 'no_such_task') {
                $keep(['done' => true] + $claimed, $end);
                return ['view' => $view(['done' => true] + $claimed), 'asked' => true, 'news' => false];
            }
            if ($e->retryAfter) {
                $wait = min($e->retryAfter, self::DAY);
                $keep(['next' => Util::now() + max(self::FLOOR, $wait), 'notBefore' => Util::now() + $wait] + $claimed, $end);
            }
            throw $e;
        }
        // What the owner lent has a record of its own, with its end. It is never kept, or answered, as a reply.
        $all = array_slice(array_values(array_filter((array) ($task['artifacts'] ?? []), 'is_array')), 0, 50);
        $isLent = static fn (array $a) => is_array($a['metadata'] ?? null) && array_key_exists(Lent::META, $a['metadata']);
        $found = [];
        foreach ($all as $a) {
            if ($isLent($a)) {
                if (isset($v['asked']) && $this->lent && empty($claimed['given']) && $this->lent->keep($held, $v['asked'], $a)) {
                    $claimed['given'] = true;
                }
                continue;
            }
            $parts = [];
            foreach ((array) ($a['parts'] ?? []) as $p) {
                $parts[] = is_string($p['text'] ?? null) ? $p['text'] : '';
            }
            $found[] = ['id' => is_string($a['artifactId'] ?? null) ? $a['artifactId'] : '', 'text' => mb_substr(implode("\n", $parts), 0, 20000), 'ai' => ($a['metadata']['agent_ai_generated'] ?? false) === true];
        }
        $every = count($found) !== count($v['replies']) ? self::FLOOR : min($v['every'] * 2, self::CEILING);
        $value = ['replies' => $found, 'done' => ($task['status']['state'] ?? null) === 'TASK_STATE_COMPLETED', 'every' => $every, 'next' => Util::now() + max(self::FLOOR, (int) ($every * random_int(80, 120) / 100))] + $claimed;
        // What the site's code was last told by a ring, so that a ring without news does not call it [0009, 5].
        $seen = Util::sha256(Util::json([$found, !empty($claimed['given'])]));
        $news = $seen !== ($v['told'] ?? Util::sha256(Util::json([[], false])));
        if ($ring) {
            $value['told'] = $seen;
        }
        $keep($value, self::until($task) + self::DAY);
        return ['view' => $view($value), 'asked' => true, 'news' => $news];
    }

    /**
     * The provider rang about one Task [proposal 0009]. What it says has been checked. Asks once, now, and answers
     * ['account', 'id', 'replies', 'done'], or null if that message is not known here or nothing changed since the last
     * ring. Nothing in a ring is shown or trusted.
     */
    public function rung(array $held, string $id): ?array
    {
        $account = $held['value']['account'];
        for ($n = 0; $n < 5; $n++) {
            try {
                $found = $this->look($account, $id, null, true);
            } catch (XacError $e) {
                if (in_array($e->code_, ['no_such_task', 'not_connected', 'reconnect'], true)) {
                    return null;
                }
                throw $e;
            }
            if ($found['asked']) {
                return !empty($found['news']) ? ['account' => $account, 'id' => $id] + $found['view'] : null;
            }
            // A ring right after another one, or while a page was asking: looked at again, not dropped.
            if (isset($found['early'])) {
                usleep((int) ($found['early'] * 1000000) + 1000);
            } elseif (empty($found['lost'])) {
                return null;
            }
        }
        return null;
    }

    /**
     * The provider rang: looks now, and calls $tell with the news of each look, as rung() answers it. The provider
     * decides how often it rings and how long its answer to a look takes, and a customer can be their own provider. So
     * that no provider holds the site's workers, at most 2 looks run at a time for one connection and 3 for the whole
     * site. A ring that finds them all taken leaves its Task in a list of at most 20, and whoever is looking takes it
     * from there; one that does not fit is left to the next ring or the next look of a page.
     */
    public function ring(array $held, string $id, callable $tell): void
    {
        $list = Util::sha256('rings ' . $held['id']);
        $next = $id;
        for ($round = 0; $next !== null && $round < 3; $round++) {
            $places = $this->enter($held['id']);
            if (!$places) {
                break;
            }
            try {
                $until = Util::now() + self::SHIFT;
                do {
                    $news = $this->rung($held, $next);
                    if ($news) {
                        $tell($news);
                    }
                    $next = Util::now() < $until ? $this->waiting($list) : null;
                } while ($next !== null);
            } finally {
                foreach ($places as $place) {
                    $this->store->take('looking', $place);
                }
            }
            $next = $this->waiting($list); // one that came between the last look at the list and leaving the place
        }
        if ($next !== null) {
            $this->wait($list, $next);
        }
    }

    /** A place among the looks that follow a ring: one of this connection's, and one of the site's. null: all are taken. */
    private function enter(string $connection): ?array
    {
        $take = function (string $name, int $most): ?string {
            for ($n = 0; $n < $most; $n++) {
                $place = Util::sha256("$name $n");
                if ($this->store->create('looking', $place, [], null, Util::now() + 90)) {
                    return $place;
                }
            }
            return null;
        };
        $mine = $take("of $connection", self::AT_ONCE);
        if ($mine === null) {
            return null;
        }
        $shared = $take('site', self::AT_ONCE_SITE);
        if ($shared === null) {
            $this->store->take('looking', $mine);
            return null;
        }
        return [$mine, $shared];
    }

    private function wait(string $list, string $id): void
    {
        for ($n = 0; $n < 10; $n++) {
            $held = $this->store->get('queued', $list);
            $ids = $held['value']['ids'] ?? [];
            if (in_array($id, $ids, true) || count($ids) >= self::WAITING) {
                return;
            }
            $ids[] = $id;
            if ($held ? $this->store->replace('queued', $list, $held['version'], ['ids' => $ids], null, Util::now() + self::CEILING) : $this->store->create('queued', $list, ['ids' => $ids], null, Util::now() + self::CEILING)) {
                return;
            }
        }
    }

    /** Takes the next Task off the list of those whose ring found no place, or null. */
    private function waiting(string $list): ?string
    {
        for ($n = 0; $n < 10; $n++) {
            $held = $this->store->get('queued', $list);
            $ids = $held['value']['ids'] ?? [];
            if (!$ids) {
                return null;
            }
            $id = array_shift($ids);
            if ($this->store->replace('queued', $list, $held['version'], ['ids' => $ids], null, $ids ? Util::now() + self::CEILING : Util::now() - 1)) {
                return is_string($id) ? $id : null;
            }
        }
        return null;
    }
}
