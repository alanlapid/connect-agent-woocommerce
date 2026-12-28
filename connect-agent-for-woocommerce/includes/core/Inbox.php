<?php
/** Writing to the agent and reading the replies the owner authorized: A2A 1.0, two operations [7]. */
declare(strict_types=1);

namespace Xac;

final class Inbox
{
    private const DAY = 86400;

    public function __construct(private readonly Store $store, private readonly Connections $connections, private readonly OAuth $oauth, private readonly Http $http)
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
        if (trim($text) === '' || mb_strlen($text, 'UTF-8') > 4000) {
            throw new XacError('bad_message', 'A message has between 1 and 4,000 characters.');
        }
        $messageId ??= Util::uuid();
        $held = $this->mine($account);
        $result = $this->call($held, 'SendMessage', ['message' => ['messageId' => $messageId, 'role' => 'ROLE_USER', 'parts' => [['text' => $text]]], 'configuration' => ['returnImmediately' => true]]);
        $task = $result['task'] ?? null;
        if (!is_string($task['id'] ?? null) || $task['id'] === '') {
            throw new XacError('refused', "The provider's answer cannot be read.", 502);
        }
        $end = self::until($task);
        $this->store->create('task', self::taskId($held, $task['id']), ['account' => $account, 'done' => false, 'replies' => [], 'every' => 30, 'next' => Util::now() + 30], null, $end + self::DAY);
        return ['id' => $task['id'], 'messageId' => $messageId, 'until' => $end];
    }

    /** The replies so far: ['replies' => [['id','text','ai']], 'done' => bool]. The text is from a stranger. */
    public function replies(string $account, string $id, ?float $budget = null): array
    {
        $held = $this->mine($account);
        $key = self::taskId($held, $id);
        $kept = $this->store->get('task', $key);
        $v = $kept['value'] ?? null;
        if (!$v || $v['account'] !== $account) {
            throw new XacError('no_such_task', 'There is no such message.', 404);
        }
        $view = static fn (array $v) => ['replies' => $v['replies'], 'done' => $v['done']];
        if ($v['done'] || Util::now() < $v['next'] || ($budget !== null && $budget <= 0)) {
            return $view($v);
        }
        // Claimed before asking, so that two pages opened at once ask only once.
        $claimed = ['next' => Util::now() + 30] + $v;
        if (!$this->store->replace('task', $key, $kept['version'], $claimed, null, Util::now() + 32 * self::DAY)) {
            return $view($claimed);
        }
        $keep = function (array $value, int $until) use ($key): void {
            $now = $this->store->get('task', $key);
            if ($now) {
                $this->store->replace('task', $key, $now['version'], $value, null, $until);
            }
        };
        try {
            $task = $this->call($held, 'GetTask', ['id' => $id], $budget);
        } catch (XacError $e) {
            if ($e->code_ === 'no_such_task') {
                $keep(['done' => true] + $claimed, Util::now() + 32 * self::DAY);
                return $view(['done' => true] + $claimed);
            }
            if ($e->retryAfter) {
                $keep(['next' => Util::now() + max(30, min($e->retryAfter, self::DAY))] + $claimed, Util::now() + 32 * self::DAY);
            }
            throw $e;
        }
        $found = [];
        foreach (array_slice(array_values(array_filter((array) ($task['artifacts'] ?? []), 'is_array')), 0, 50) as $a) {
            $parts = [];
            foreach ((array) ($a['parts'] ?? []) as $p) {
                $parts[] = is_string($p['text'] ?? null) ? $p['text'] : '';
            }
            $found[] = ['id' => (string) ($a['artifactId'] ?? ''), 'text' => mb_substr(implode("\n", $parts), 0, 20000), 'ai' => ($a['metadata']['agent_ai_generated'] ?? false) === true];
        }
        $every = count($found) !== count($v['replies']) ? 30 : min($v['every'] * 2, 3600);
        $value = ['replies' => $found, 'done' => ($task['status']['state'] ?? null) === 'TASK_STATE_COMPLETED', 'every' => $every, 'next' => Util::now() + max(30, (int) ($every * random_int(80, 120) / 100))] + $claimed;
        $keep($value, self::until($task) + self::DAY);
        return $view($value);
    }
}
