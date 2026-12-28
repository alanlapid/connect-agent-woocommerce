<?php
/** The owner's passkey for this site, checked here [proposal 0001, a draft for v0.2]. */
declare(strict_types=1);

namespace Xac;

final class Proof
{
    public const META = 'com.xagentconnect/approval-proof';
    private const B64 = '/^[A-Za-z0-9_-]+$/D';
    private const MAX_STATEMENT = 32768;
    private const SKEW = 30;

    private static function isObject(mixed $v): bool
    {
        return $v instanceof \stdClass || (is_array($v) && $v !== [] && !array_is_list($v));
    }

    /** An OpenSSL key for the public half of a P-256 JWK, or null if the point is not on the curve. */
    private static function publicKey(array $jwk): ?\OpenSSLAsymmetricKey
    {
        try {
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200' . '04') . Util::unb64($jwk['x']) . Util::unb64($jwk['y']);
        } catch (\Throwable) {
            return null;
        }
        $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
        while (openssl_error_string() !== false) { // leave no error behind for whoever asks next
        }
        return $key === false ? null : $key;
    }

    /**
     * The key to record with a connection, from the claims of the ID token of the code exchange [section 5]. Never from a
     * refresh, a call or metadata. null: there is none that can be used. $localOrigins: http origins of this machine, for tests.
     */
    public static function keyOf(array $claims, array $localOrigins = []): ?array
    {
        $k = $claims['agent_approval_key'] ?? null;
        if (!is_array($k) || array_is_list($k) || ($k['type'] ?? null) !== 'webauthn-1' || !is_string($k['credential_id'] ?? null) || !preg_match(self::B64, $k['credential_id']) || strlen($k['credential_id']) > 1400
            || !is_array($k['jwk'] ?? null) || !is_string($k['rp_id'] ?? null) || $k['rp_id'] === '' || !is_string($k['origin'] ?? null)) {
            return null;
        }
        $jwk = ['kty' => $k['jwk']['kty'] ?? null, 'crv' => $k['jwk']['crv'] ?? null, 'x' => $k['jwk']['x'] ?? null, 'y' => $k['jwk']['y'] ?? null];
        if (array_key_exists('d', $k['jwk']) || count(Jose::signingKeys([$jwk + ['kid' => 'approval']])) !== 1 || !self::publicKey($jwk)) {
            return null;
        }
        // The origin exactly as a browser writes it: lower case, no path, no default port.
        $local = in_array($k['origin'], $localOrigins, true);
        if (!preg_match('#^(https?)://([a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?)(?::([1-9][0-9]{0,4}))?$#D', $k['origin'], $m) || ($m[1] !== 'https' && !$local) || ($m[1] === 'https' && ($m[3] ?? '') === '443')) {
            return null;
        }
        if ($m[2] !== $k['rp_id'] && !str_ends_with($m[2], '.' . $k['rp_id'])) {
            return null;
        }
        return ['type' => 'webauthn-1', 'rp_id' => $k['rp_id'], 'origin' => $k['origin'], 'credential_id' => $k['credential_id'], 'jwk' => $jwk];
    }

    private static function need(bool $ok, string $why): void
    {
        if (!$ok) {
            throw new \RuntimeException($why);
        }
    }

    /**
     * Points 1 to 9 of section 7. Throws with the point that fails; answers the hash of the statement.
     * $params: those of the signed body, as json_decode gives them without the array flag. $tool: the definition this site serves now, read the same way.
     */
    public static function verify(?array $key, string $issuer, string $clientId, string $sub, string $approvalId, \stdClass $params, mixed $tool): string
    {
        $proof = ($params->_meta ?? null) instanceof \stdClass ? ($params->_meta->{self::META} ?? null) : null;
        self::need($key !== null && $proof instanceof \stdClass && ($proof->type ?? null) === $key['type'], '1: no proof for the recorded key');
        foreach (['statement', 'authenticatorData', 'clientDataJSON', 'signature'] as $m) {
            self::need(is_string($proof->$m ?? null) && preg_match(self::B64, $proof->$m) === 1, "1: $m is missing");
        }
        try {
            [$bytes, $auth, $clientData, $signature] = [Util::unb64($proof->statement), Util::unb64($proof->authenticatorData), Util::unb64($proof->clientDataJSON), Util::unb64($proof->signature)];
        } catch (\Throwable) {
            throw new \RuntimeException('1: not base64url');
        }
        self::need(strlen($bytes) <= self::MAX_STATEMENT, '2: the statement is too large');
        try {
            $s = IJson::parse($bytes);
        } catch (\Throwable $e) {
            throw new \RuntimeException('2: ' . $e->getMessage());
        }
        self::need($s instanceof \stdClass, '2: not an object');
        self::need(($s->type ?? null) === 'urn:agent-handle:approval:1', '2: another kind of statement');
        self::need(($s->iss ?? null) === $issuer && ($s->aud ?? null) === $clientId && ($s->sub ?? null) === $sub, '3: for another connection');
        self::need(($s->approval_id ?? null) === $approvalId, '3: for another approval');
        $args = $params->arguments ?? new \stdClass();
        self::need(!IJson::inexact($args), 'a number that JSON does not keep exactly');
        self::need($tool instanceof \stdClass && ($s->tool ?? null) instanceof \stdClass && ($s->tool->name ?? null) === ($params->name ?? null) && IJson::stable($s->tool) === IJson::stable($tool), '4: another action, or its definition changed');
        self::need(($s->arguments ?? null) instanceof \stdClass && $args instanceof \stdClass && IJson::stable($s->arguments) === IJson::stable($args), '5: other arguments');
        $t = Util::now();
        $whole = static fn (mixed $v) => is_int($v) || (is_float($v) && floor($v) === $v);
        self::need($whole($s->iat ?? null) && $whole($s->exp ?? null) && $s->exp > $s->iat && $s->exp - $s->iat <= 900 && $s->iat <= $t + self::SKEW && $s->exp >= $t - self::SKEW, '6: not valid now');
        try {
            $c = IJson::parse($clientData);
        } catch (\Throwable) {
            throw new \RuntimeException('7: clientDataJSON cannot be read');
        }
        self::need($c instanceof \stdClass && ($c->type ?? null) === 'webauthn.get' && ($c->origin ?? null) === $key['origin'] && ($c->crossOrigin ?? null) !== true, '7: signed on another page');
        self::need(($c->challenge ?? null) === Util::sha256("xac-approval-v1\0" . $bytes), '7: the signature is for another statement');
        self::need(strlen($auth) >= 37 && hash_equals(hash('sha256', $key['rp_id'], true), substr($auth, 0, 32)), '8: another RP ID');
        self::need((ord($auth[32]) & 0x05) === 0x05, '8: no user verification');
        $public = self::publicKey($key['jwk']);
        $ok = $public !== null && openssl_verify($auth . hash('sha256', $clientData, true), $signature, $public, OPENSSL_ALGO_SHA256) === 1;
        while (openssl_error_string() !== false) {
        }
        self::need($ok, '9: the signature is not valid');
        return Util::sha256($bytes);
    }
}
