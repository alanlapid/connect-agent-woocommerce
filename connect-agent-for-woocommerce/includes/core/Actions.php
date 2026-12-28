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
    ) {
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

    private function perform(array $held, string $approvalId, string $name, mixed $args): array
    {
        $action = $this->actions[$name] ?? null;
        if (!$action) {
            return self::say('There is no such action.', true);
        }
        $problem = strlen(Util::json($args)) > 8192 ? 'arguments: too large' : Schema::problem($action['inputSchema'], $args);
        if ($problem) {
            return self::say("The action was not run. $problem.", true);
        }
        try {
            $said = ($action['run'])((array) $args, ['account' => $held['value']['account'], 'handle' => $held['value']['handle'], 'approvalId' => $approvalId]);
            return self::say(mb_substr(is_string($said) ? $said : 'Done.', 0, 20000));
        } catch (ActionRefused $e) {
            return self::say(mb_substr($e->getMessage(), 0, 20000), true);
        }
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
        // One execution for each (iss, sub, approval_id): whoever creates the record runs the action [8.3].
        $key = Util::sha256(Util::json([$claims['iss'], $claims['sub'], $claims['approval_id']]));
        $what = Util::sha256(self::stable([$name, $args]));
        if (!$this->store->create('approval', $key, ['what' => $what, 'name' => $name, 'account' => $held['value']['account'], 'since' => Util::now()], Util::now() + 600)) {
            $before = $this->store->get('approval', $key)['value'] ?? null;
            if ($before && $before['what'] !== $what) {
                return $refuse(409, 40901, 'This approval_id was used for another call', ['reason' => 'approval_conflict']);
            }
            return isset($before['result']) ? $reply($before['result']) : $refuse(409, 40902, 'The first request is still running', ['reason' => 'approval_in_progress']);
        }
        try {
            $result = $this->perform($held, $claims['approval_id'], $name, $args);
            $r = $this->store->get('approval', $key);
            $this->store->replace('approval', $key, $r['version'], $r['value'] + ['result' => $result], null, Util::now() + 25 * 3600);
            return $reply($result);
        } catch (\Throwable $e) {
            // It may have taken effect or not. The record stays in progress, so nothing runs it again.
            ($this->log)("action $name: " . $e->getMessage());
            return ['status' => 500, 'headers' => [], 'body' => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32603, 'message' => 'The outcome is unknown']]];
        }
    }
}
