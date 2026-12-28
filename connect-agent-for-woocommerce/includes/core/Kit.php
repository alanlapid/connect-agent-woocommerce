<?php
/** Puts the parts together and answers the addresses of the protocol. */
declare(strict_types=1);

namespace Xac;

final class Kit
{
    public readonly string $clientId;
    public readonly Connections $connections;
    public readonly OAuth $oauth;
    public readonly Inbox $inbox;
    public readonly Trust $trust;
    public readonly Discovery $discovery;
    private readonly Actions $server;
    private readonly \Closure $log;
    private readonly Http $http;
    /** The drafts for v0.2 that are on [proposal 0013]. All off: the site is one of v0.1, and announces only that. */
    public readonly array $modules;
    /** @var list<string> */
    public readonly array $versions;

    /**
     * origin: https origin of the site. name. key: Jose::newKey(). store. account: returns the signed-in account id or null.
     * actions: name => [description, inputSchema, run]. providers: [[name, issuer]]. after: path. local: dev only,
     * ['browser' => 'http://localhost:8080', 'origins' => [https origin => http origin]].
     * extra: further check of a connect form, returns bool.
     * modules: playbook (the document, without client_id), bell, proofs ('requested' or 'required'), receipts, notices,
     * messageProofs ('sign' or 'promise'). updated, ended: called with the news of a ring and of an ended connection.
     */
    public function __construct(private readonly array $o)
    {
        $this->log = \Closure::fromCallable($o['log'] ?? static fn (string $m) => error_log("[xagentconnect] $m"));
        $this->clientId = $o['origin'] . '/.well-known/agent-client/client.json';
        $http = $this->http = new Http($o['local']['origins'] ?? []);
        $m = $this->modules = ($o['modules'] ?? []) + ['playbook' => null, 'bell' => false, 'proofs' => null, 'receipts' => false, 'notices' => false, 'messageProofs' => null];
        if (empty($o['actions'])) { // these three are about actions: without any they are off
            $m = $this->modules = ['playbook' => null, 'proofs' => null, 'receipts' => false] + $m;
        }
        $this->versions = Versions::announced($m['playbook'] !== null, $m['bell']);
        $this->discovery = new Discovery($http, $this->versions);
        $this->connections = new Connections($o['store']);
        $this->oauth = new OAuth($o['store'], $this->connections, $this->discovery, $http, $o['key'], $this->clientId, $o['origin'] . '/agent/callback', $this->log);
        $this->trust = new Trust($o['store'], $this->discovery, $http, $this->connections);
        $this->server = new Actions($o['store'], $this->connections, $this->trust, $this->clientId, $o['origin'] . '/mcp', $o['actions'] ?? [], $this->log);
        $this->inbox = new Inbox($o['store'], $this->connections, $this->oauth, $http);
    }

    public function metadata(): array
    {
        $origin = $this->o['origin'];
        return ['client_id' => $this->clientId, 'client_name' => $this->o['name'], 'redirect_uris' => ["$origin/agent/callback"], 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'],
            'token_endpoint_auth_methods_supported' => ['private_key_jwt'], 'id_token_signed_response_alg' => 'ES256', 'jwks_uri' => "$origin/agent/jwks.json"]
            + (!empty($this->o['actions']) ? ['agent_actions_mcp_url' => "$origin/mcp"] : []);
    }

    /** At most 3 look-ups at a time on the whole site, so that slow hosts cannot take every PHP worker. */
    private function slot(): string
    {
        for ($n = 0; $n < 3; $n++) {
            if ($this->o['store']->create('slot', "s$n", [], null, Util::now() + 40)) {
                return "s$n";
            }
        }
        throw new XacError('busy', 'Many people are connecting. Try again in a moment.', 503, 10);
    }

    /** A place among those who may be waiting for a provider: one for each account, 3 on the site. */
    private function enter(string $who): array
    {
        $mine = Util::sha256("connect $who");
        if (!$this->o['store']->create('slot', $mine, [], null, Util::now() + 40)) {
            throw new XacError('busy', 'Your last try is still running. Try again in a moment.', 503, 10);
        }
        try {
            return [$mine, $this->slot()];
        } catch (XacError $e) {
            $this->o['store']->take('slot', $mine);
            throw $e;
        }
    }

    private function leave(array $places): void
    {
        foreach ($places as $place) {
            $this->o['store']->take('slot', $place);
        }
    }

    public function disconnect(string $account): bool
    {
        $held = $this->connections->ofAccount($account);
        return !$held || $this->oauth->end($held);
    }

    /** Offered providers that say they can create an agent. Looked up by tick() only, never because a page was opened. */
    public function providers(): array
    {
        $can = $this->o['store']->get('offered', 'list')['value']['issuers'] ?? [];
        return array_values(array_filter($this->o['providers'] ?? [], static fn ($p) => in_array($p['issuer'], $can, true)));
    }

    public function lookAtProviders(): void
    {
        $found = [];
        foreach ($this->o['providers'] ?? [] as $p) {
            try {
                $this->discovery->signUp($p['issuer']);
                $found[] = $p['issuer'];
            } catch (\Throwable $e) {
                ($this->log)("provider {$p['issuer']}: {$e->getMessage()}");
            }
        }
        $store = $this->o['store'];
        $held = $store->get('offered', 'list');
        $held ? $store->replace('offered', 'list', $held['version'], ['issuers' => $found]) : $store->create('offered', 'list', ['issuers' => $found]);
    }

    /** Renews the tokens and pinned keys of connections nobody used for 7 days [8.3]. */
    public function tick(int $limit = 100): void
    {
        $this->lookAtProviders();
        foreach ($this->o['store']->due('connection', Util::now(), $limit) as ['id' => $id, 'value' => $value]) {
            try {
                if (($this->connections->ofAccount($value['account'])['id'] ?? null) !== $id) {
                    $this->oauth->end(['id' => $id, 'value' => $value]);
                    continue;
                }
                $held = $this->oauth->refresh(['id' => $id, 'value' => $value]);
                if ($held && empty($held['value']['suspended']) && in_array('agent:act', $held['value']['scopes'], true)) {
                    $this->trust->keysFor($held);
                }
            } catch (\Throwable $e) {
                ($this->log)('tick: ' . $e->getMessage());
                $this->connections->update($id, $value['grant'], static fn (array $v) => ['maintainAt' => Util::now() + 6 * 3600] + $v);
            }
        }
    }

    public function handles(string $path): bool
    {
        return in_array($path, ['/.well-known/agent-client/client.json', '/agent/jwks.json', '/agent/connect', '/agent/callback', '/agent/disconnect', '/mcp'], true) && ($path !== '/mcp' || !empty($this->o['actions']));
    }

    private static function send(int $status, string $body, array $headers = []): void
    {
        http_response_code($status);
        foreach ($headers + ['cache-control' => 'no-store', 'x-content-type-options' => 'nosniff', 'x-frame-options' => 'DENY', 'referrer-policy' => 'same-origin', 'content-security-policy' => "default-src 'none'; frame-ancestors 'none'; base-uri 'none'"] as $k => $v) {
            header("$k: $v");
        }
        echo $body;
    }

    private static function json(int $status, mixed $value, array $headers = []): void
    {
        self::send($status, $value === null ? '' : Util::json($value), $headers + ['content-type' => 'application/json']);
    }

    private function page(int $status, string $message, int $retryAfter = 0): void
    {
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        self::send($status, '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>That did not work</title><h1>That did not work</h1><p>' . $e($message) . '</p><p><a href="' . $e($this->o['after'] ?? '/') . '">Back</a></p></html>',
            ['content-type' => 'text/html; charset=utf-8'] + ($retryAfter ? ['retry-after' => (string) $retryAfter] : []));
    }

    private function cookie(string $value, int $seconds): void
    {
        $local = isset($this->o['local']);
        setcookie($local ? 'xac-signin' : '__Host-xac-signin', $value, ['expires' => $seconds ? Util::now() + $seconds : 1, 'path' => '/', 'secure' => !$local, 'httponly' => true, 'samesite' => 'Lax']);
    }

    private function signedIn(): string
    {
        $id = ($this->o['account'])();
        if ($id === null) {
            throw new XacError('signed_out', 'Sign in first, then connect your agent.', 401);
        }
        return $id;
    }

    /** Only a form of this site may start or end a connection [6.4]. */
    private function form(array $headers, array $post): void
    {
        if (($headers['origin'] ?? null) !== ($this->o['local']['browser'] ?? $this->o['origin']) || !in_array($headers['sec-fetch-site'] ?? null, [null, 'same-origin'], true) || (isset($this->o['extra']) && !($this->o['extra'])($post))) {
            throw new XacError('cross_site', 'This can only be done from a page of this site.', 403);
        }
    }

    /** At most 5 look-ups a minute for each account: each one makes requests to a host that the person typed. */
    private function allow(string $account): void
    {
        $minute = intdiv(Util::now(), 60);
        for ($n = 0; $n < 5; $n++) {
            if ($this->o['store']->create('try', Util::sha256("$account $minute $n"), [], null, Util::now() + 61)) {
                return;
            }
        }
        throw new XacError('too_many', 'Too many attempts. Wait a minute.', 429, 60);
    }

    /** Answers one request of one of the protocol's addresses. $headers: lower case names. */
    public function handle(string $method, string $path, string $query, array $headers, string $body, array $post): void
    {
        $method = $method === 'HEAD' ? 'GET' : $method;
        try {
            switch ("$method $path") {
                case 'GET /.well-known/agent-client/client.json':
                    self::json(200, $this->metadata());
                    return;
                case 'GET /agent/jwks.json':
                    self::json(200, ['keys' => [$this->o['key']['jwk']]]);
                    return;
                case 'GET /agent/connect':
                    self::send(303, '', ['location' => $this->o['after'] ?? '/']);
                    return;
                case 'POST /agent/connect':
                    $this->form($headers, $post);
                    $who = $this->signedIn();
                    $this->allow($who);
                    $chosen = $post['provider'] ?? null;
                    // only one of the site's own list: the browser does not name an address for this server to call
                    if ($chosen !== null && !in_array($chosen, array_column($this->o['providers'] ?? [], 'issuer'), true)) {
                        throw new XacError('unknown_provider', "That provider is not offered here. Type your agent's address instead.");
                    }
                    $places = $this->enter($who);
                    try {
                        $this->http->deadline(15);
                        ['url' => $url, 'secret' => $secret] = $this->oauth->start(is_string($post['handle'] ?? null) ? $post['handle'] : '', $who, !empty($this->o['actions']), $chosen);
                    } finally {
                        $this->http->deadline(null);
                        $this->leave($places);
                    }
                    foreach ($this->o['local']['origins'] ?? [] as $from => $to) {
                        if (str_starts_with($url, "$from/")) {
                            $url = $to . substr($url, strlen($from));
                        }
                    }
                    $this->cookie($secret, 900);
                    self::send(303, '', ['location' => $url]);
                    return;
                case 'GET /agent/callback':
                    $name = isset($this->o['local']) ? 'xac-signin' : '__Host-xac-signin';
                    preg_match('/(?:^|; )' . $name . '=([\w-]{43})(?:;|$)/', $headers['cookie'] ?? '', $m);
                    $who = ($this->o['account'])();
                    $places = $who === null ? [] : $this->enter($who); // refused here, the sign-in can be tried again
                    try {
                        $this->http->deadline(25);
                        $value = $this->oauth->finish($query, $m[1] ?? null, $who);
                    } finally {
                        $this->http->deadline(null);
                        $this->leave($places);
                    }
                    if (isset($this->o['connected'])) {
                        ($this->o['connected'])($value);
                    }
                    $this->cookie('', 0);
                    self::send(303, '', ['location' => $this->o['after'] ?? '/']);
                    return;
                case 'POST /agent/disconnect':
                    $this->form($headers, $post);
                    $who = $this->signedIn();
                    $this->disconnect($who);
                    if (isset($this->o['disconnected'])) {
                        ($this->o['disconnected'])($who);
                    }
                    self::send(303, '', ['location' => $this->o['after'] ?? '/']);
                    return;
                case 'POST /mcp':
                    if (strlen($body) > 65536) {
                        self::json(413, ['error' => 'too_large']);
                        return;
                    }
                    ignore_user_abort(true); // a hung up caller does not undo an approved call [8.1]
                    $a = $this->server->answer($headers, $body);
                    self::json($a['status'], $a['body'], $a['headers']);
                    return;
                default:
                    self::send(405, '', ['allow' => in_array($path, ['/mcp', '/agent/disconnect'], true) ? 'POST' : 'GET']);
            }
        } catch (\Throwable $e) {
            $known = $e instanceof XacError;
            if (!$known || $e->getPrevious() || $e->status >= 500) {
                ($this->log)("$method $path: " . ($e->getPrevious() ?? $e)->getMessage());
            }
            if ($path === '/mcp') {
                self::json($known ? $e->status : 503, ['error' => $known ? $e->code_ : 'temporarily_unavailable'], ['retry-after' => (string) ($known && $e->retryAfter ? $e->retryAfter : 10)]);
                return;
            }
            $this->page($known ? $e->status : 500, $known ? $e->getMessage() : 'Something went wrong. Look at your connection before you try again.', $known ? $e->retryAfter : 0);
        }
    }
}
