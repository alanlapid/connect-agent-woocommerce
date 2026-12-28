<?php
/** The OAuth client: starting a connection, coming back, refreshing and revoking [6]. */
declare(strict_types=1);

namespace Xac;

final class OAuth
{
    private const SKEW = 30;
    private const WEEK = 604800;

    public function __construct(
        private readonly Store $store,
        private readonly Connections $connections,
        private readonly Discovery $discovery,
        private readonly Http $http,
        private readonly array $key,
        private readonly string $clientId,
        private readonly string $redirectUri,
        private readonly \Closure $log,
        /** null, 'requested' or 'required' [proposal 0001]. */
        private readonly ?string $proofs = null,
        private readonly ?Grants $grants = null,
        /** http origins of this machine, for tests. */
        private readonly array $localOrigins = [],
    ) {
    }

    private static function text(mixed $v): bool
    {
        return is_string($v) && $v !== '';
    }

    /** A new assertion for each request, for one issuer and never for an endpoint [6.1]. */
    private function post(string $url, string $issuer, array $fields): array
    {
        $iat = Util::now();
        $assertion = Jose::sign($this->key, 'client-authentication+jwt', ['iss' => $this->clientId, 'sub' => $this->clientId, 'aud' => $issuer, 'jti' => Util::uuid(), 'iat' => $iat, 'exp' => $iat + 60]);
        $fields += ['client_id' => $this->clientId, 'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'client_assertion' => $assertion];
        return $this->http->request($url, 'POST', ['content-type' => 'application/x-www-form-urlencoded', 'accept' => 'application/json'], http_build_query($fields, '', '&'));
    }

    private function revoke(string $iss, array $endpoints, string $refresh): bool
    {
        for ($n = 0; $n < 2; $n++) {
            try {
                $r = $this->http->within(5, fn () => $this->post($endpoints['revocation'], $iss, ['token' => $refresh, 'token_type_hint' => 'refresh_token']));
                if ($r['status'] === 200) {
                    return true;
                }
                if ($r['status'] < 500) {
                    return false;
                }
            } catch (\RuntimeException) { // once more
            }
        }
        return false;
    }

    /** Ends a connection: here at once, then at the provider. Answers whether the provider confirmed. */
    public function end(array $held): bool
    {
        $v = $this->connections->forget($held);
        $confirmed = $v === null || $this->revoke($v['iss'], $v['endpoints'], $v['refresh']);
        if (!$confirmed) {
            ($this->log)('the provider did not confirm the end of a connection');
        }
        return $confirmed;
    }

    /** @return array{url: string, secret: string} where to send the browser, and what goes in its cookie */
    public function start(string $typed, string $account, bool $wantsActions, ?string $create = null): array
    {
        $d = $create !== null ? $this->discovery->signUp($create) + ['create' => true] : $this->discovery->discover($typed);
        $secret = Util::random();
        $tx = $d + ['account' => $account, 'state' => Util::random(), 'nonce' => Util::random(), 'verifier' => Util::random()];
        // A site that requires proofs asks no actions of a provider that cannot give them [0001, 4].
        $tx['scopes'] = array_merge(['openid', 'agent:inbox'], $wantsActions && $d['offersActions'] && ($this->proofs !== 'required' || $d['offersProofs']) ? ['agent:act'] : []);
        $this->store->create('signin', Util::sha256($secret), $tx, null, Util::now() + 900);
        $query = ['response_type' => 'code', 'client_id' => $this->clientId, 'redirect_uri' => $this->redirectUri, 'scope' => implode(' ', $tx['scopes'])]
            + ($create !== null ? ['prompt' => 'create'] : ['resource' => $d['inbox'], 'login_hint' => $d['handle']])
            + ['agent_profile_version' => $d['version'], 'state' => $tx['state'], 'nonce' => $tx['nonce'], 'code_challenge' => Util::sha256($tx['verifier']), 'code_challenge_method' => 'S256'];
        $url = $d['endpoints']['authorization'];
        return ['url' => $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986), 'secret' => $secret];
    }

    /** Did the provider make the connection under the version that was asked for [0013, 4]? An ID token without the claim means 0.1. */
    public static function sameVersion(array $claims, string $asked): bool
    {
        return ($claims['agent_profile_version'] ?? '0.1') === $asked;
    }

    /** The ID token of a code exchange, checked in full. @return array{claims: array, keys: array} */
    private function identity(array $tx, mixed $idToken): array
    {
        if (!self::text($idToken)) {
            throw new \RuntimeException('no ID token');
        }
        $keys = Jose::providerKeys($this->http->document($tx['endpoints']['jwks'])['keys'] ?? null);
        if (!Jose::verifiedBy($idToken, $keys)) {
            throw new \RuntimeException('the ID token is not signed by the provider');
        }
        $c = Jose::decode($idToken)['claims'];
        $aud = (array) ($c['aud'] ?? []);
        $s = Util::now();
        if (($c['iss'] ?? null) !== $tx['issuer'] || $aud !== [$this->clientId] || (isset($c['azp']) && $c['azp'] !== $this->clientId)) {
            throw new \RuntimeException('the ID token is for somebody else');
        }
        if (!is_int($c['exp'] ?? null) || !is_int($c['iat'] ?? null) || $c['exp'] <= $s - self::SKEW || $c['iat'] > $s + self::SKEW) {
            throw new \RuntimeException('the ID token is not valid now');
        }
        if (($c['nonce'] ?? null) !== $tx['nonce']) {
            throw new \RuntimeException('the ID token belongs to another sign-in');
        }
        if (!self::text($c['sub'] ?? null) || strlen($c['sub']) > 255) {
            throw new \RuntimeException('the ID token has no usable sub');
        }
        // The version travels through the person's browser. Under 0.2 the provider signs the one it recorded [0013, 4],
        // so that nobody on the way leaves the two sides with different ones. v0.1 has no such claim: without it, 0.1.
        if (!self::sameVersion($c, $tx['version'])) {
            throw new \RuntimeException('the provider made the connection under another version');
        }
        return ['claims' => $c, 'keys' => $keys];
    }

    /** The way back. $query: the raw query string. $secret: from this browser's cookie. $account: who is signed in now. */
    public function finish(string $query, ?string $secret, ?string $account): array
    {
        $all = [];
        foreach (explode('&', $query) as $pair) {
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $all[urldecode($k)][] = urldecode($v);
        }
        $one = static function (string $name) use ($all): ?string {
            if (count($all[$name] ?? []) > 1) {
                throw new XacError('bad_answer', "The provider's answer cannot be read. Start again.");
            }
            return $all[$name][0] ?? null;
        };
        $mine = static fn () => new XacError('wrong_browser', 'This does not belong to a connection started in this browser. Start again.');
        $id = $secret === null || $secret === '' ? null : Util::sha256($secret);
        $seen = $id === null ? null : ($this->store->get('signin', $id)['value'] ?? null);
        // Looked at before it is used up, so that a link from elsewhere cannot spoil a connection under way.
        if (!$seen || $one('state') !== $seen['state']) {
            throw $mine();
        }
        if ($seen['account'] !== $account) {
            throw new XacError('wrong_account', 'You signed in to another account meanwhile. Start again.', 403);
        }
        $tx = $this->store->take('signin', $id);
        if (!$tx || $tx['state'] !== $seen['state']) {
            throw $mine();
        }
        if ($one('iss') !== $tx['issuer']) {
            throw new XacError('wrong_issuer', 'The answer came from an unexpected provider. Nothing was connected.');
        }
        $error = $one('error');
        if ($error !== null) {
            throw $error === 'access_denied' ? new XacError('denied', 'The connection was not allowed. Nothing was connected.') : new XacError('provider_error', 'The provider could not complete the connection.');
        }
        $code = $one('code');
        if (!self::text($code)) {
            throw new XacError('bad_answer', "The provider's answer has no code. Start again.");
        }
        $create = !empty($tx['create']);
        try { // a code exchange is never repeated [6.4]
            $r = $this->post($tx['endpoints']['token'], $tx['issuer'], ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->redirectUri, 'code_verifier' => $tx['verifier']] + ($create ? [] : ['resource' => $tx['inbox']]));
        } catch (\RuntimeException $e) {
            throw new XacError('provider_error', 'The provider did not answer. Start again.', 502, 0, $e);
        }
        $t = $r['json'];
        if ($r['status'] !== 200 || !is_array($t)) {
            throw new XacError('provider_error', 'The provider refused to complete the connection. Start again.', 502);
        }
        try {
            if (!self::text($t['access_token'] ?? null) || !self::text($t['refresh_token'] ?? null) || !is_string($t['token_type'] ?? null) || strcasecmp($t['token_type'], 'bearer') !== 0) {
                throw new \RuntimeException('a token is missing');
            }
            $who = $this->identity($tx, $t['id_token'] ?? null);
            $handle = $who['claims']['agent_handle'] ?? null;
            if (!$create) {
                if ($handle !== $tx['handle']) {
                    throw new \RuntimeException('another handle');
                }
                $agent = $tx;
            } else {
                // A new agent [6.6]: nothing is used until discovery from its handle leads back to the chosen provider.
                if (!is_string($handle) || Discovery::normalize($handle)['handle'] !== $handle) {
                    throw new \RuntimeException('no handle');
                }
                $agent = $this->discovery->discover($handle);
                if ($agent['issuer'] !== $tx['issuer']) {
                    throw new \RuntimeException('the handle leads to another provider');
                }
            }
            $scopes = self::text($t['scope'] ?? null) ? array_values(array_intersect(array_unique(explode(' ', $t['scope'])), $tx['scopes'])) : [];
            if (!in_array('agent:inbox', $scopes, true)) {
                throw new \RuntimeException('the inbox was not granted');
            }
        } catch (\Throwable $e) {
            if (self::text($t['refresh_token'] ?? null)) {
                $this->revoke($tx['issuer'], $tx['endpoints'], $t['refresh_token']);
            }
            throw new XacError('identity', "The provider's answer does not match " . ($create ? 'the provider you chose' : 'the address you typed') . '. Nothing was connected.', 502, 0, $e);
        }
        // The key is taken here and nowhere else [0001, 5]. No key, no actions, when the site requires one, when the
        // provider said it gives one [0001, 4], or when this account had one: a key never just goes away.
        $approvalKey = $this->proofs && in_array('agent:act', $scopes, true) ? Proof::keyOf($who['claims'], $this->localOrigins) : null;
        $before = $this->proofs ? ($this->store->get('proofkey', Util::sha256($account))['value']['thumbprint'] ?? null) : null;
        $noActions = false;
        if ($this->proofs && !$approvalKey && in_array('agent:act', $scopes, true) && ($this->proofs === 'required' || !empty($tx['offersProofs']) || $before)) {
            $scopes = array_values(array_diff($scopes, ['agent:act']));
            $noActions = true;
        }
        // An address says who somebody is as little as a telephone number does. If this account knew it with another
        // agent behind, the person is told [0013, 6]. Only this account: that others here knew it is their affair.
        $name = Util::sha256($agent['handle']);
        $agentId = Connections::id($tx['issuer'], $who['claims']['sub']);
        $live = $this->connections->ofAccount($account);
        $knew = $this->store->get('address', Util::sha256($account))['value']['agents'][$name] ?? ($live && $live['value']['handle'] === $agent['handle'] ? $live['id'] : null);
        $addressChanged = $knew !== null && $knew !== $agentId;
        // The provider's name for this connection, from here and never from a refresh [0003, 4]. One that was used
        // before names the earlier connection, and a notice about that one must not end this one.
        $named = $this->grants ? Endings::referenceOf($who['claims']['agent_connection'] ?? null) : null;
        $ref = $named !== null && ($this->connections->get($agentId)['value']['ref'] ?? null) !== $named && !$this->grants->get(Grants::idOf(['iss' => $tx['issuer'], 'sub' => $who['claims']['sub'], 'ref' => $named])) ? $named : null;
        $value = ($ref !== null ? ['ref' => $ref] : []) + ($approvalKey ? ['approvalKey' => $approvalKey] : []) + ($noActions ? ['noActions' => 'proof'] : []) + ($addressChanged ? ['addressChanged' => true] : []) + ['iss' => $tx['issuer'], 'endpoints' => $tx['endpoints'], 'refresh' => $t['refresh_token'], 'access' => $t['access_token'], 'sub' => $who['claims']['sub'], 'account' => $account,
            'handle' => $agent['handle'], 'inbox' => $agent['inbox'], 'tenant' => $agent['tenant'], 'scopes' => $scopes, 'pinned' => $who['keys'], 'version' => $tx['version'],
            'grant' => Util::random(12), 'connectedAt' => Util::now(), 'refreshedAt' => Util::now(), 'maintainAt' => Util::now() + self::WEEK];
        try {
            $other = $this->connections->link($value);
        } catch (\Throwable $e) {
            $this->revoke($value['iss'], $value['endpoints'], $value['refresh']);
            throw $e;
        }
        if ($other) {
            try {
                $this->end($other);
            } catch (\Throwable $e) {
                ($this->log)('replace: ' . $e->getMessage());
            }
        }
        // For the site to know: a key that changed is a risk event [0001, 5]. The mark outlives a disconnection.
        if ($approvalKey) {
            try {
                $mark = Jose::thumbprint($approvalKey['jwk']);
                $id = Util::sha256($account);
                if ($before && $before !== $mark) {
                    $value['keyChanged'] = true;
                }
                if (!$this->store->create('proofkey', $id, ['thumbprint' => $mark])) {
                    $held = $this->store->get('proofkey', $id);
                    if ($held) {
                        $this->store->replace('proofkey', $id, $held['version'], ['thumbprint' => $mark]);
                    }
                }
            } catch (\Throwable $e) {
                ($this->log)('proof key: ' . $e->getMessage());
            }
        }
        try { // which agent this account last saw behind each address: the last 20
            for ($n = 0, $id = Util::sha256($account); $n < 5; $n++) {
                $held = $this->store->get('address', $id);
                $agents = $held['value']['agents'] ?? [];
                if (($agents[$name] ?? null) === $agentId) {
                    break;
                }
                unset($agents[$name]);
                $agents = array_slice($agents, -19, null, true) + [$name => $agentId];
                if ($held ? $this->store->replace('address', $id, $held['version'], ['agents' => $agents]) : $this->store->create('address', $id, ['agents' => $agents])) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            ($this->log)('address: ' . $e->getMessage());
        }
        return $value;
    }

    /** Refresh, one at a time for each connection [6.4]. Answers the connection, or null if it ended. */
    public function refresh(array $held): ?array
    {
        ['id' => $id, 'value' => $old] = $held;
        $read = function () use ($id, $old): ?array {
            $c = $this->connections->get($id);
            return $c && $c['value']['grant'] === $old['grant'] ? $c : null;
        };
        $moved = static fn (?array $c) => !$c || !empty($c['value']['suspended']) || $c['value']['access'] !== $old['access'];
        for ($n = 0; !$this->store->create('refresh', $id, [], null, Util::now() + 70); $n++) {
            if ($n === 40) {
                throw XacError::unavailable();
            }
            usleep(250000);
            $c = $read();
            if ($moved($c)) {
                return $c;
            }
        }
        try {
            $c = $read();
            if ($moved($c)) {
                return $c;
            }
            $began = Util::now();
            $r = null;
            $busy = 0;
            for ($n = 0; $n < 3; $n++) {
                if ($n) {
                    $s = min($busy, 30);
                    if (Util::now() - $began + $s > 45) {
                        break;
                    }
                    sleep($s);
                }
                try {
                    $r = $this->post($old['endpoints']['token'], $old['iss'], ['grant_type' => 'refresh_token', 'refresh_token' => $c['value']['refresh'], 'resource' => $old['inbox']]);
                } catch (\RuntimeException) {
                    $r = null;
                }
                if ($r && $r['status'] < 500) {
                    break;
                }
                $busy = $r ? Http::retryAfter($r['headers']) : 0;
            }
            if (!$r || $r['status'] >= 500) {
                throw XacError::unavailable('The provider cannot be reached at the moment.', $busy ?: 10);
            }
            if ($r['status'] === 429) {
                throw XacError::unavailable('The provider asks us to wait.', Http::retryAfter($r['headers']) ?: 30);
            }
            $t = $r['json'];
            if ($r['status'] === 200 && self::text($t['access_token'] ?? null)) {
                $new = self::text($t['refresh_token'] ?? null) ? $t['refresh_token'] : null;
                $kept = $this->connections->update($id, $old['grant'], static function (array $v) use ($t, $new): array {
                    $v['refresh'] = $new ?? $v['refresh'];
                    $v['access'] = $t['access_token'];
                    if (is_string($t['scope'] ?? null) && $t['scope'] !== '') {
                        $v['scopes'] = array_values(array_intersect($v['scopes'], explode(' ', $t['scope'])));
                    }
                    $v['refreshedAt'] = Util::now();
                    $v['maintainAt'] = Util::now() + self::WEEK;
                    return $v;
                });
                if (!$kept && $new !== null) {
                    $this->revoke($old['iss'], $old['endpoints'], $new); // disconnected meanwhile
                }
                return $kept;
            }
            if (($t['error'] ?? null) === 'invalid_grant') {
                return $this->suspend($held, 'ended');
            }
            throw new XacError('provider_error', 'The provider refused to renew the connection.', 502);
        } finally {
            $this->store->take('refresh', $id);
        }
    }

    public function suspend(array $held, string $why): ?array
    {
        return $this->connections->update($held['id'], $held['value']['grant'], static fn (array $v) => ['suspended' => $why] + $v);
    }
}
