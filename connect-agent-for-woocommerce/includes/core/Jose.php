<?php
/** JWT and JWK for ES256, the one algorithm of the specification [8.3]. */
declare(strict_types=1);

namespace Xac;

final class Jose
{
    /** A new private key: ['pem' => ..., 'jwk' => public JWK]. */
    public static function newKey(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new \RuntimeException('OpenSSL cannot make an EC key on this server');
        }
        $ec = openssl_pkey_get_details($key)['ec'];
        $jwk = ['kty' => 'EC', 'crv' => 'P-256', 'x' => Util::b64(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)), 'y' => Util::b64(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))];
        return ['pem' => $pem, 'jwk' => self::publicPart($jwk + ['kid' => substr(self::thumbprint($jwk), 0, 16)])];
    }

    public static function publicPart(array $k): array
    {
        return ['kty' => $k['kty'], 'crv' => $k['crv'], 'x' => $k['x'], 'y' => $k['y'], 'kid' => $k['kid'], 'alg' => 'ES256', 'use' => 'sig'];
    }

    /** RFC 7638. */
    public static function thumbprint(array $k): string
    {
        return Util::sha256(Util::json(['crv' => $k['crv'], 'kty' => $k['kty'], 'x' => $k['x'], 'y' => $k['y']]));
    }

    private static function coordinate(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $v) === 1 && Util::b64(Util::unb64($v)) === $v;
    }

    /** The keys of a JWK Set that count. Every other key is ignored. */
    public static function signingKeys(mixed $keys): array
    {
        $out = [];
        foreach (is_array($keys) ? $keys : [] as $k) {
            if (is_array($k) && ($k['kty'] ?? null) === 'EC' && ($k['crv'] ?? null) === 'P-256' && self::coordinate($k['x'] ?? null) && self::coordinate($k['y'] ?? null)
                && !array_key_exists('d', $k) && is_string($k['kid'] ?? null) && $k['kid'] !== '' && in_array($k['use'] ?? null, [null, 'sig'], true) && in_array($k['alg'] ?? null, [null, 'ES256'], true)) {
                $out[] = $k;
            }
        }
        return $out;
    }

    /** A provider's keys: 100 at most, one for each kid. */
    public static function providerKeys(mixed $keys): array
    {
        $by = [];
        foreach (self::signingKeys($keys) as $k) {
            if (count($by) < 100 && !isset($by['k' . $k['kid']])) {
                $by['k' . $k['kid']] = self::publicPart($k);
            }
        }
        return array_values($by);
    }

    public static function sign(array $key, string $typ, array $claims): string
    {
        $input = Util::b64(Util::json(['typ' => $typ, 'alg' => 'ES256', 'kid' => $key['jwk']['kid']])) . '.' . Util::b64(Util::json($claims));
        if (!openssl_sign($input, $der, $key['pem'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('signing failed');
        }
        return $input . '.' . Util::b64(self::derToRaw($der));
    }

    /** Reads a compact JWS without checking it. @return array{header: array, claims: array, input: string, signature: string} */
    public static function decode(string $token): array
    {
        $p = explode('.', $token);
        if (count($p) !== 3) {
            throw new \InvalidArgumentException('not a compact JWS');
        }
        $read = static function (string $s): array {
            $o = json_decode(Util::unb64($s), false, 32, JSON_THROW_ON_ERROR);
            if (!$o instanceof \stdClass) {
                throw new \InvalidArgumentException('not an object');
            }
            return json_decode(Util::unb64($s), true, 32, JSON_THROW_ON_ERROR);
        };
        return ['header' => $read($p[0]), 'claims' => $read($p[1]), 'input' => "$p[0].$p[1]", 'signature' => Util::unb64($p[2])];
    }

    /** Is this token signed by the key that its kid names, one of these? */
    public static function verifiedBy(string $token, array $keys): bool
    {
        $t = self::decode($token);
        if (($t['header']['alg'] ?? null) !== 'ES256' || array_key_exists('crit', $t['header']) || strlen($t['signature']) !== 64) {
            return false;
        }
        foreach (self::signingKeys($keys) as $k) {
            if ($k['kid'] !== ($t['header']['kid'] ?? null)) {
                continue;
            }
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200' . '04') . Util::unb64($k['x']) . Util::unb64($k['y']);
            $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
            if ($key !== false && openssl_verify($t['input'], self::rawToDer($t['signature']), $key, OPENSSL_ALGO_SHA256) === 1) {
                return true;
            }
        }
        return false;
    }

    private static function derToRaw(string $der): string
    {
        $i = 2 + (ord($der[1]) > 0x80 ? ord($der[1]) - 0x80 : 0);
        $out = '';
        for ($n = 0; $n < 2; $n++) {
            $len = ord($der[$i + 1]);
            $out .= str_pad(ltrim(substr($der, $i + 2, $len), "\0"), 32, "\0", STR_PAD_LEFT);
            $i += 2 + $len;
        }
        return $out;
    }

    private static function rawToDer(string $raw): string
    {
        $int = static function (string $v): string {
            $v = ltrim($v, "\0");
            if ($v === '' || ord($v[0]) > 0x7f) {
                $v = "\0" . $v;
            }
            return "\x02" . chr(strlen($v)) . $v;
        };
        $body = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
        return "\x30" . chr(strlen($body)) . $body;
    }
}
