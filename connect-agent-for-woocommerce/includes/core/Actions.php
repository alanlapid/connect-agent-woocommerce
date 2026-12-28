<?php
/** The actions of the site: an MCP server that runs only what a connected provider signed [8.1, 8.3, 8.5]. */
declare(strict_types=1);

namespace Xac;

/** Throw this from an action that did nothing and will not. Its text goes to the agent's owner. */
final class ActionRefused extends \RuntimeException
{
}

final class Actions
{
    private const MCP = '2026-07-28';
    private const META = 'io.modelcontextprotocol/';
    private const SKEW = 30;

    /** @param array<string, array{description: string, inputSchema: array, run: callable}> $actions */
    public function __construct(
        private readonly Store $store,
        private readonly Connections $connections,
        private readonly Trust $trust,
        private readonly string $clientId,
        private readonly string $url,
        private readonly array $actions,
        private readonly \Closure $log,
        /** null, 'requested' or 'required': the owner's passkey signs each call [proposal 0001]. */
        private readonly ?string $proofs = null,
        /** Does the site sign what it ran, when asked [proposal 0004]? */
        private readonly bool $receipts = false,
        /** The site's signing key, for receipts. */
        private readonly ?array $key = null,
        private readonly ?Grants $grants = null,
    ) {
    }

    /** The definition of one action exactly as it is served, read back from JSON: what a proof is compared with [0001, 7]. */
    private function served(string $name): ?\stdClass
    {
        foreach ($this->tools() as $t) {
            if ($t['name'] === $name) {
                return json_decode(Util::json($t), false, 64, JSON_THROW_ON_ERROR);
            }
        }
        return null;
    }

    /** What is wrong with a call of an action of this site, or null. The provider checks the same. */
    public function problemOf(string $name, array $args): ?string
    {
        $action = $this->actions[$name] ?? null;
        if (!$action) {
            return 'There is no such action';
        }
        try {
            $json = Util::json((object) $args);
            $sent = json_decode($json, false, 17, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return 'arguments: only plain JSON values, at most 16 levels';
        }
        return strlen($json) > 8192 ? 'arguments: too large' : Schema::problem($action['inputSchema'], $sent);
    }

    /** Does this connection still stand, as the same grant? Read again, because an action can take long. */
    private function standing(array $held): bool
    {
        $c = $this->connections->ofAccount($held['value']['account']);
        if (!$c || $c['id'] !== $held['id'] || $c['value']['grant'] !== $held['value']['grant'] || Connections::suspended($c['value'])) {
            return false;
        }
        return !($this->grants && isset($c['value']['ref']) && isset($this->grants->get(Grants::idOf($c['value']))['ended']));
    }

    private function tools(): array
    {
        $out = [];
        foreach ($this->actions as $name => $a) {
            $schema = $a['inputSchema'];
            $schema['properties'] = (object) ($schema['properties'] ?? []);
            $out[] = ['name' => (string) $name, 'description' => $a['description'], 'inputSchema' => $schema];
        }
        return $out;
    }

    /** Whose call is this? null for every reason alike. Throws if a check cannot be made now. */
    private function authenticate(?string $authorization, string $body, mixed $rpc): ?array
    {
        if (!preg_match('/^Bearer ([\w-]+\.[\w-]+\.[\w-]+)$/iD', $authorization ?? '', $m)) {
            return null;
        }
        $token = $m[1];
        try {
            ['header' => $h, 'claims' => $c] = Jose::decode($token);
        } catch (\Throwable) {
            return null;
        }
        $s = Util::now();
        $text = static fn ($v) => is_string($v) && $v !== '';
        if (($h['typ'] ?? null) !== 'agent-call+jwt' || ($h['alg'] ?? null) !== 'ES256' || array_key_exists('crit', $h) || !$text($h['kid'] ?? null)
            || !$text($c['iss'] ?? null) || !$text($c['sub'] ?? null) || !$text($c['jti'] ?? null)) {
            return null;
        }
        if (($c['aud'] ?? null) !== $this->clientId || ($c['htm'] ?? null) !== 'POST' || ($c['htu'] ?? null) !== $this->url || ($c['body_sha256'] ?? null) !== Util::sha256($body)) {
            return null;
        }
        if (!is_int($c['iat'] ?? null) || !is_int($c['exp'] ?? null) || $c['iat'] > $s + self::SKEW || $c['exp'] < $s - self::SKEW || $c['exp'] < $c['iat'] || $c['exp'] - $c['iat'] > 60) {
            return null;
        }
        if ($rpc === 'tools/call' ? !$text($c['approval_id'] ?? null) : array_key_exists('approval_id', $c)) {
            return null;
        }
        $id = Connections::id($c['iss'], $c['sub']);
        $live = static fn (?array $r) => $r && in_array('agent:act', $r['value']['scopes'], true) && !Connections::suspended($r['value']);
        $held = $this->connections->get($id);
        if (!$live($held) || !Jose::verifiedBy($token, $this->trust->keysFor($held, $h['kid']))) {
            return null;
        }
        // It may have ended while the keys were read. And its account must show it.
        $still = $this->connections->ofAccount($held['value']['account']);
        if (!$live($still) || $still['id'] !== $id || $still['value']['grant'] !== $held['value']['grant']) {
            return null;
        }
        // Used up only now, so that nobody but the signer can spend a jti.
        if (!$this->store->create('jti', Util::sha256(Util::json([$c['iss'], $c['jti']])), [], null, $c['exp'] + 2 * self::SKEW + 1)) {
            return null;
        }
        return ['held' => $still, 'claims' => $c];
    }

    private static function say(string $text, bool $isError = false): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]]] + ($isError ? ['isError' => true] : []);
    }

    private static function stable(mixed $v): string
    {
        if ($v instanceof \stdClass) {
            $a = get_object_vars($v);
            ksort($a, SORT_STRING);
            $out = [];
            foreach ($a as $k => $x) {
                $out[] = Util::json((string) $k) . ':' . self::stable($x);
            }
            return '{' . implode(',', $out) . '}';
        }
        return is_array($v) ? '[' . implode(',', array_map(self::stable(...), $v)) . ']' : Util::json($v);
    }

    /**
     * Runs one action. $fate: what became of it, 'done', 'not_done', 'waiting' or 'unknown'. $asked: what a receipt says
     * about the request, or null if none was asked for [0004]. $proof: the owner's half, if it was checked [0001].
     */
    private function perform(array $held, array $claims, string $name, mixed $args, ?array $asked, ?array $proof, string &$fate): array
    {
        $fate = 'not_done';
        $action = $this->actions[$name] ?? null;
        if (!$action) {
            return self::say('There is no such action.', true);
        }
        $given = (array) $args;
        $nothing = static fn () => ['status' => 'not_done', 'arguments' => $given, 'recipients' => []];
        $problem = strlen(Util::json($args)) > 8192 ? 'arguments: too large' : Schema::problem($action['inputSchema'], $args);
        if ($problem) {
            return $this->sealed(self::say("The action was not run. $problem.", true), $name, $claims, $asked, $nothing);
        }
        $facts = [];
        $stopped = false;
        $context = ['account' => $held['value']['account'], 'handle' => $held['value']['handle'], 'approvalId' => $claims['approval_id'], 'approval' => $proof ? 'webauthn-1' : 'provider_statement',
            // What took effect, as the code that did it says [0004, 4]. Without it there is no receipt.
            'ran' => static function (array $what) use (&$facts): void {
                $facts[] = $what;
            },
            // Ask at the last moment before the effect. After false nothing may take effect, and the answer says that nothing was done [0003, 6].
            'stillConnected' => function () use ($held, &$stopped): bool {
                $stopped = !$this->standing($held);
                return !$stopped;
            }] + ($proof ? ['evidence' => $proof] : []);
        try {
            $said = ($action['run'])($given, $context);
            if ($stopped && !$facts) {
                return $this->sealed(Endings::STOPPED, $name, $claims, $asked, $nothing);
            }
            $states = array_unique(array_map(static fn ($f) => $f['status'] ?? 'done', $facts));
            $fate = count($states) !== 1 ? 'done' : match ($states[0]) { 'awaiting_confirmation' => 'waiting', 'unknown' => 'unknown', default => 'done' };
            return $this->sealed(self::say(mb_substr(is_string($said) ? $said : 'Done.', 0, 20000)), $name, $claims, $asked, $facts ? static function () use ($facts): array {
                if (count($facts) > 1) {
                    throw new \RuntimeException('ran(): call it once, with every recipient');
                }
                return $facts[0] + ['status' => 'done'];
            } : null);
        } catch (ActionRefused $e) {
            if ($stopped && !$facts) {
                return $this->sealed(Endings::STOPPED, $name, $claims, $asked, $nothing);
            }
            $why = self::say(mb_substr($e->getMessage(), 0, 20000), true);
            if ($facts) { // it said both: "refused" and "this took effect" cannot both be signed, so nothing is
                $fate = 'unknown';
                ($this->log)("receipt of $name: ran() was called and the action was then refused");
                return $why;
            }
            return $this->sealed($why, $name, $claims, $asked, $nothing);
        }
    }

    /** The answer with the site's signed receipt, if one was asked for and the fact can be signed. Never changes the outcome [0004, 5]. */
    private function sealed(array $result, string $name, array $claims, ?array $asked, ?callable $what): array
    {
        if (!$asked || !$what || !$this->key) {
            return $result;
        }
        try {
            $signed = Receipt::claims($what(), $name, !empty($result['isError']), Util::now());
            $jws = Jose::sign($this->key, 'agent-receipt+jwt', ['iss' => $this->clientId, 'aud' => $claims['iss'], 'sub' => $claims['sub'], 'iat' => Util::now(), 'jti' => Util::uuid(), 'approval_id' => $claims['approval_id'],
                'asked' => $asked['request'], 'approved' => $asked['approved']] + $signed);
            if (strlen($jws) > 65536) {
                throw new \RuntimeException('the receipt is larger than 64 KB');
            }
            return $result + ['_meta' => [Receipt::META => $jws]];
        } catch (\Throwable $e) {
            ($this->log)("receipt of $name: " . $e->getMessage());
            return $result;
        }
    }

    /**
     * Writes the outcome, unless there is one. Answers the outcome that counts. An action of a connection that can be
     * asked about [0003] is kept for longer.
     */
    private function settle(string $key, array $result, string $effect): ?array
    {
        for ($n = 0; $n < 20; $n++) {
            $r = $this->store->get('approval', $key);
            if (!$r) {
                return null;
            }
            if (isset($r['value']['result'])) {
                return $r['value']['result'];
            }
            $gid = $r['value']['gid'] ?? null;
            if ($this->store->replace('approval', $key, $r['version'], $r['value'] + ['result' => $result, 'effect' => $effect], null, Util::now() + ($gid ? Grants::KEEP : 25 * 3600))) {
                if ($gid && $this->grants) {
                    try {
                        $this->grants->leave($gid, $key); // the end of the connection reads the record itself
                    } catch (\Throwable $e) {
                        ($this->log)('settle: ' . $e->getMessage());
                    }
                }
                return $result;
            }
        }
        throw new \RuntimeException('the record of an action is changing too often');
    }

    /** One POST. $headers: lower case names. $body: the exact bytes. @return array{status: int, body: ?array, headers: array} */
    public function answer(array $headers, string $body): array
    {
        $m = json_decode($body, false, 32);
        $m = $m instanceof \stdClass ? $m : new \stdClass();
        $authorization = $headers['authorization'] ?? null;
        $who = $this->authenticate($authorization, $body, $m->method ?? null);
        if (!$who) {
            return ['status' => 401, 'body' => null, 'headers' => ['www-authenticate' => $authorization ? 'Bearer error="invalid_token"' : 'Bearer']];
        }
        $id = isset($m->id) && (is_string($m->id) || is_int($m->id) || is_float($m->id)) ? $m->id : null;
        $reply = static fn (array $result) => ['status' => 200, 'headers' => [], 'body' => ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['resultType' => 'complete'] + $result]];
        $refuse = static fn (int $status, int $code, string $message, ?array $data = null) => ['status' => $status, 'headers' => [], 'body' => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message] + ($data ? ['data' => $data] : [])]];
        $method = $m->method ?? null;
        if ($id === null || ($m->jsonrpc ?? null) !== '2.0' || !is_string($method)) {
            return $refuse(400, -32600, 'Not a request');
        }
        // The headers must repeat the signed body. From here on only the body counts [8.1].
        $params = ($m->params ?? null) instanceof \stdClass ? $m->params : new \stdClass();
        $meta = ($params->_meta ?? null) instanceof \stdClass ? get_object_vars($params->_meta) : [];
        $version = $meta[self::META . 'protocolVersion'] ?? null;
        if (!is_string($version) || !(($meta[self::META . 'clientCapabilities'] ?? null) instanceof \stdClass)) {
            return $refuse(400, -32602, 'Missing _meta fields');
        }
        if (($headers['mcp-protocol-version'] ?? null) !== $version || ($headers['mcp-method'] ?? null) !== $method || ($method === 'tools/call' && ($headers['mcp-name'] ?? null) !== ($params->name ?? null))) {
            return $refuse(400, -32020, 'Header mismatch');
        }
        if ($version !== self::MCP) {
            return $refuse(400, -32022, 'Unsupported protocol version', ['supported' => [self::MCP], 'requested' => $version]);
        }
        if ($method === 'server/discover') {
            return $reply(['supportedVersions' => [self::MCP], 'capabilities' => ['tools' => new \stdClass()], 'ttlMs' => 0, 'cacheScope' => 'private']);
        }
        if ($method === 'tools/list') {
            return $reply(['tools' => $this->tools(), 'ttlMs' => 0, 'cacheScope' => 'private']);
        }
        if ($method !== 'tools/call') {
            return $refuse(404, -32601, 'Method not found');
        }
        ['held' => $held, 'claims' => $claims] = $who;
        $name = $params->name ?? null;
        $args = $params->arguments ?? new \stdClass();
        if (!is_string($name)) {
            return $refuse(400, -32602, 'No tool name');
        }
        // Without a request there is no receipt [0004, 3]: a stored one is left out for a repeat that does not ask.
        $wanted = $this->receipts && ($meta[Receipt::REQUEST] ?? null) === Receipt::TYPE;
        $outcome = static function (array $r) use ($wanted, $reply): array {
            if (!$wanted && isset($r['_meta'])) {
                unset($r['_meta'][Receipt::META]);
                if (!$r['_meta']) {
                    unset($r['_meta']);
                }
            }
            return $reply($r);
        };
        // Before anything runs or is answered from the record [0001, 7]. No fallback to the call token alone.
        $proof = null;
        $evidence = ['evidence' => 'provider_statement'];
        if ($this->proofs && ($this->proofs === 'required' || isset($held['value']['approvalKey']))) {
            try {
                $key = $held['value']['approvalKey'] ?? null;
                $statement = Proof::verify($key, $held['value']['iss'], $this->clientId, $held['value']['sub'], $claims['approval_id'], $params, $this->served($name));
                $proof = ['proof' => json_decode(Util::json($params->_meta->{Proof::META}), true), 'key' => $key];
                $evidence = ['evidence' => 'webauthn-1', 'statement_sha256' => $statement, 'key_sha256' => Jose::thumbprint($key['jwk'])];
            } catch (\Throwable $e) {
                ($this->log)("approval proof of $name: " . $e->getMessage());
                return $refuse(403, 40301, "The owner's approval could not be checked", ['reason' => 'approval_proof']);
            }
        }
        // One execution for each (iss, sub, approval_id): whoever creates the record runs the action [8.3].
        $key = Util::sha256(Util::json([$claims['iss'], $claims['sub'], $claims['approval_id']]));
        $what = Util::sha256(self::stable([$name, $args]));
        // The end of a connection and the start of an action are decided in one record [0003, 6].
        $gid = $this->grants && isset($held['value']['ref']) ? Grants::idOf($held['value']) : null;
        if ($gid && !$this->store->get('approval', $key) && !$this->grants->enter($held['value'], $key, $claims['approval_id'])) {
            return ['status' => 401, 'body' => null, 'headers' => ['www-authenticate' => 'Bearer error="invalid_token"']];
        }
        if (!$this->store->create('approval', $key, ['what' => $what, 'name' => $name, 'account' => $held['value']['account'], 'since' => Util::now(), 'grant' => $held['value']['grant']] + ($gid ? ['gid' => $gid] : []), Util::now() + 600)) {
            $before = $this->store->get('approval', $key)['value'] ?? null;
            if ($before && $before['what'] === null) {
                return $outcome($before['result']); // the connection ended before this call arrived
            }
            if ($before && $before['what'] !== $what) {
                return $refuse(409, 40901, 'This approval_id was used for another call', ['reason' => 'approval_conflict']);
            }
            return isset($before['result']) ? $outcome($before['result']) : $refuse(409, 40902, 'The first request is still running', ['reason' => 'approval_in_progress']);
        }
        try {
            $fate = 'not_done';
            $result = $this->perform($held, $claims, $name, $args, $wanted ? ['request' => ['body_sha256' => $claims['body_sha256']], 'approved' => $evidence] : null, $proof, $fate);
            return $outcome($this->settle($key, $result, $fate) ?? $result);
        } catch (\Throwable $e) {
            // It may have taken effect or not. The record stays in progress, so nothing runs it again.
            ($this->log)("action $name: " . $e->getMessage());
            return ['status' => 500, 'headers' => [], 'body' => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32603, 'message' => 'The outcome is unknown']]];
        }
    }
}
