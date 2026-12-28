<?php
/** From what a person typed to the provider that answers for it [3, 4]. Everything read here is hostile input. */
declare(strict_types=1);

namespace Xac;

final class Discovery
{
    private const OPENID = 'http://openid.net/specs/connect/1.0/issuer';
    private const OWN = 'urn:agent-handle:rel:issuer';
    private const CARD = 'urn:agent-handle:rel:agent-card';
    /** @param list<string> $versions those this site speaks [2.1; proposal 0013] */
    public function __construct(private readonly Http $http, private readonly array $versions = ['0.1'])
    {
    }

    /** @return array{handle: string, host: string, resource: string} */
    public static function normalize(string $input): array
    {
        $typed = preg_replace('/^@/', '', trim($input));
        $typed = strtr($typed, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
        $parts = explode('@', $typed);
        if (count($parts) > 2 || !mb_check_encoding($typed, 'UTF-8') || preg_match('#[/\\\\?\#:\s\[\]%\x00-\x1f\x7f]#u', $typed)) {
            throw new \InvalidArgumentException('not a handle');
        }
        if (count($parts) === 2 && !preg_match('/^[a-z0-9._-]{1,64}$/D', $parts[0])) {
            throw new \InvalidArgumentException('not a handle: the name is not allowed');
        }
        $domain = $parts[count($parts) - 1];
        idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ, INTL_IDNA_VARIANT_UTS46, $info);
        // UTS #46 with CheckHyphens false; PHP always checks them. Leading and trailing hyphens are refused below.
        $host = ($info['errors'] ?? 1) & ~(IDNA_ERROR_HYPHEN_3_4 | IDNA_ERROR_LEADING_HYPHEN | IDNA_ERROR_TRAILING_HYPHEN) ? false : ($info['result'] ?? false);
        $labels = $host === false ? [] : explode('.', $host);
        $bad = array_filter($labels, static fn ($l) => !preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D', $l));
        if ($host === false || count($labels) < 2 || strlen($host) > 253 || $bad || !preg_match('/^[a-z]/', $labels[count($labels) - 1])) {
            throw new \InvalidArgumentException('not a handle: the domain is not allowed');
        }
        $handle = count($parts) === 2 ? "$parts[0]@$host" : $host;
        return ['handle' => $handle, 'host' => $host, 'resource' => count($parts) === 2 ? "acct:$handle" : "https://$handle"];
    }

    public static function isHttps(mixed $v): bool
    {
        if (!is_string($v) || str_contains($v, '#') || preg_match('/[\x00-\x20]/', $v)) {
            return false;
        }
        $u = parse_url($v);
        return is_array($u) && ($u['scheme'] ?? '') === 'https' && !empty($u['host']) && !isset($u['user']) && !isset($u['pass']);
    }

    private static function has(mixed $list, string ...$wanted): bool
    {
        return is_array($list) && !array_diff($wanted, array_filter($list, 'is_string'));
    }

    private static function unfit(string $why, ?\Throwable $previous = null): XacError
    {
        return new XacError('unsupported_provider', "That provider cannot be used here: $why.", 502, 0, $previous);
    }

    /** The metadata of a provider. The issuer inside must be the one that was asked. */
    public function metadata(string $issuer): array
    {
        $m = $this->http->document(rtrim($issuer, '/') . '/.well-known/openid-configuration');
        if (($m['issuer'] ?? null) !== $issuer || !self::isHttps($m['jwks_uri'] ?? null)) {
            throw new \RuntimeException("the provider's metadata names another issuer, or no keys");
        }
        return $m;
    }

    /** What the metadata must say [4.2], and what a site uses of it. */
    private function profile(array $m): array
    {
        $version = Versions::highestCommon($m['agent_profile_versions_supported'] ?? null, $this->versions);
        if ($version === null) {
            throw self::unfit('it speaks no version of xAgentConnect that this site speaks');
        }
        foreach (['authorization_endpoint', 'token_endpoint', 'revocation_endpoint'] as $k) {
            if (!self::isHttps($m[$k] ?? null)) {
                throw self::unfit('its metadata lacks something that is required');
            }
        }
        if (!self::has($m['scopes_supported'] ?? null, 'openid', 'agent:inbox') || !self::has($m['code_challenge_methods_supported'] ?? null, 'S256')
            || ($m['client_id_metadata_document_supported'] ?? null) !== true || ($m['authorization_response_iss_parameter_supported'] ?? null) !== true
            || !self::has($m['token_endpoint_auth_methods_supported'] ?? null, 'private_key_jwt') || !self::has($m['token_endpoint_auth_signing_alg_values_supported'] ?? null, 'ES256')
            || !self::has($m['id_token_signing_alg_values_supported'] ?? null, 'ES256')) {
            throw self::unfit('its metadata lacks something that is required');
        }
        return ['version' => $version, 'offersActions' => self::has($m['scopes_supported'], 'agent:act'), 'offersProofs' => self::has($m['agent_approval_proofs_supported'] ?? null, 'webauthn-1'),
            'endpoints' => ['authorization' => $m['authorization_endpoint'], 'token' => $m['token_endpoint'], 'revocation' => $m['revocation_endpoint'], 'jwks' => $m['jwks_uri']]];
    }

    /** A provider offered to a person without a handle [6.6]: it must list "create". */
    public function signUp(string $issuer): array
    {
        try {
            $m = $this->metadata($issuer);
        } catch (\RuntimeException $e) {
            throw self::unfit('it did not answer as expected', $e);
        }
        if (!self::has($m['prompt_values_supported'] ?? null, 'create')) {
            throw self::unfit('it does not offer to create an agent here');
        }
        return ['issuer' => $issuer] + $this->profile($m);
    }

    /** WebFinger follows redirects on the same host only, at most 3 [4.1]. */
    private function webfinger(string $host, string $resource): array
    {
        $url = "https://$host/.well-known/webfinger?resource=" . rawurlencode($resource);
        for ($hop = 0; ; $hop++) {
            $r = $this->http->request($url, 'GET', ['accept' => 'application/jrd+json, application/json']);
            if (!in_array($r['status'], [301, 302, 303, 307, 308], true)) {
                return $r;
            }
            $to = $r['headers']['location'] ?? '';
            if (str_starts_with($to, '/') && !str_starts_with($to, '//')) {
                $to = "https://$host$to";
            }
            if ($hop === 3 || !self::isHttps($to) || strtolower((string) parse_url($to, PHP_URL_HOST)) !== $host || (parse_url($to, PHP_URL_PORT) ?? 443) !== 443) {
                throw new \RuntimeException('redirected elsewhere');
            }
            $url = $to;
        }
    }

    public function discover(string $typed): array
    {
        try {
            $h = self::normalize($typed);
        } catch (\InvalidArgumentException) {
            throw new XacError('not_a_handle', "That is not an agent's address. It looks like @name.provider.example or name@provider.example.");
        }
        $none = static fn (?\Throwable $e = null) => new XacError('not_found', 'No agent was found at that address.', 400, 0, $e);
        try {
            $wf = $this->webfinger($h['host'], $h['resource']);
        } catch (\RuntimeException $e) {
            throw $none($e);
        }
        $links = array_values(array_filter(is_array($wf['json']['links'] ?? null) ? $wf['json']['links'] : [], 'is_array'));
        $of = static fn (string $rel) => array_values(array_filter($links, static fn ($l) => ($l['rel'] ?? null) === $rel));
        $only = static fn (string $rel) => count($of($rel)) === 1 ? ($of($rel)[0]['href'] ?? null) : null;
        $issuer = $only($of(self::OWN) ? self::OWN : self::OPENID);
        $card = $only(self::CARD);
        if ($wf['status'] !== 200 || ($wf['json']['subject'] ?? null) !== $h['resource'] || !self::isHttps($issuer) || str_contains($issuer, '?') || !self::isHttps($card)) {
            throw $none();
        }
        try {
            $meta = $this->metadata($issuer);
            $agent = $this->http->document($card);
        } catch (\RuntimeException $e) {
            throw self::unfit('it did not answer as expected', $e);
        }
        $offer = $this->profile($meta);
        $entry = null;
        foreach (is_array($agent['supportedInterfaces'] ?? null) ? $agent['supportedInterfaces'] : [] as $i) {
            if (is_array($i) && ($i['protocolBinding'] ?? null) === 'JSONRPC' && ($i['protocolVersion'] ?? null) === '1.0') {
                $entry = $i;
                break;
            }
        }
        $tenant = $entry['tenant'] ?? null;
        if (!self::isHttps($entry['url'] ?? null) || !($tenant === null || is_string($tenant))) {
            throw self::unfit('the agent has no usable inbox');
        }
        // RFC 9728: the well-known part goes between the host and the path.
        $u = parse_url($entry['url']);
        $path = ($u['path'] ?? '/') === '/' ? '' : $u['path'];
        $at = 'https://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '') . '/.well-known/oauth-protected-resource' . $path . (isset($u['query']) ? '?' . $u['query'] : '');
        try {
            $resource = $this->http->document($at);
        } catch (\RuntimeException $e) {
            throw self::unfit('the inbox does not say who protects it', $e);
        }
        if (($resource['resource'] ?? null) !== $entry['url'] || !self::has($resource['authorization_servers'] ?? null, $issuer)) {
            throw self::unfit('the inbox belongs to another provider');
        }
        return ['handle' => $h['handle'], 'issuer' => $issuer, 'inbox' => $entry['url'], 'tenant' => $tenant] + $offer;
    }
}
