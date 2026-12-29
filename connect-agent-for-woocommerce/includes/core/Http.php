<?php
/** Requests to addresses somebody else chose [10.1]: https only, public addresses only, pinned, no redirects, limits. */
declare(strict_types=1);

namespace Xac;

final class Http
{
    private const BLOCKED4 = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.31.196.0/24', '192.52.193.0/24', '192.88.99.0/24', '192.168.0.0/16', '192.175.48.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'];
    private const BLOCKED6 = ['2001::/23', '2001:db8::/32', '2002::/16', '2620:4f:8000::/48', '3fff::/20'];

    private ?float $until = null;

    /** Everything from now on ends within so many seconds. null lifts it. */
    public function deadline(?float $seconds): void
    {
        $this->until = $seconds === null ? null : microtime(true) + $seconds;
    }

    /** Runs $fn with a deadline of its own, whatever is left of the outer one: for clean-ups that must still happen. */
    public function within(float $seconds, callable $fn): mixed
    {
        $outer = $this->until;
        $this->deadline($seconds);
        try {
            return $fn();
        } finally {
            $this->until = $outer;
        }
    }

    /** @param array<string,string> $local https origin => http origin of this machine. Development only. */
    public function __construct(private readonly array $local = [])
    {
    }

    public static function isPublic(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        $in = static function (string $cidr) use ($bin): bool {
            [$net, $bits] = explode('/', $cidr);
            $n = inet_pton($net);
            if (strlen($n) !== strlen($bin)) {
                return false;
            }
            $bytes = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            return substr($n, 0, $bytes) === substr($bin, 0, $bytes) && ($rest === 0 || (ord($n[$bytes]) >> (8 - $rest)) === (ord($bin[$bytes]) >> (8 - $rest)));
        };
        $four = strlen($bin) === 4;
        if (!$four && !$in('2000::/3')) {
            return false; // loopback, link-local, private, multicast, IPv4-mapped and NAT64 are all outside global unicast
        }
        foreach ($four ? self::BLOCKED4 : self::BLOCKED6 as $cidr) {
            if ($in($cidr)) {
                return false;
            }
        }
        return true;
    }

    private static function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $found = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
            $found[] = $r['ipv6'];
        }
        return $found;
    }

    /** @return array{status: int, headers: array<string,string>, text: string, json: mixed} */
    public function request(string $url, string $method = 'GET', array $headers = [], ?string $body = null, int $limit = 262144, float $timeout = 10): array
    {
        if ($this->until !== null) {
            $timeout = min($timeout, $this->until - microtime(true));
        }
        if ($timeout <= 0.05) { // curl reads 0 milliseconds as no limit
            throw new \RuntimeException('no time left');
        }
        $u = parse_url($url);
        if (!is_array($u) || empty($u['host']) || isset($u['user']) || isset($u['pass']) || ($u['scheme'] ?? '') !== 'https' || preg_match('/[\x00-\x20\\\\]/', $url)) {
            throw new \RuntimeException('refused: not a plain https URL');
        }
        // curl decodes and converts other spellings, and would then look up another name than the one checked here.
        if (!preg_match('/^([A-Za-z0-9.-]+|\[[0-9A-Fa-f:.]+\])$/D', $u['host'])) {
            throw new \RuntimeException('refused: not a plain host name');
        }
        $origin = 'https://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        $options = [];
        if (isset($this->local[$origin])) {
            $to = parse_url($this->local[$origin]);
            $url = 'http://127.0.0.1:' . ($to['port'] ?? 80) . ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
        } else {
            $host = trim($u['host'], '[]');
            $ips = self::resolve($host);
            // One private address among public ones is enough to refuse.
            if (!$ips || array_filter($ips, static fn ($ip) => !self::isPublic($ip))) {
                throw new \RuntimeException("refused: $host does not resolve to public addresses only");
            }
            $options[CURLOPT_RESOLVE] = [$host . ':' . ($u['port'] ?? 443) . ':' . implode(',', array_map(static fn ($ip) => str_contains($ip, ':') ? "[$ip]" : $ip, $ips))];
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if ($this->until !== null) { // looking the name up took some of it
            $timeout = min($timeout, $this->until - microtime(true));
            if ($timeout <= 0.05) {
                throw new \RuntimeException('no time left');
            }
        }
        $text = '';
        $got = [];
        $lines = [];
        foreach ($headers + ['user-agent' => 'xagentconnect/0.1', 'accept-encoding' => 'identity', 'expect' => ''] as $k => $v) {
            $lines[] = "$k: $v";
        }
        $h = curl_init($url);
        curl_setopt_array($h, $options + [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $lines, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000), CURLOPT_CONNECTTIMEOUT_MS => (int) (min(5, $timeout) * 1000), CURLOPT_NOSIGNAL => true, CURLOPT_PROXY => '',
            CURLOPT_HEADERFUNCTION => static function ($h, string $line) use (&$got): int {
                $p = explode(':', $line, 2);
                if (count($p) === 2) {
                    $k = strtolower(trim($p[0]));
                    $got[$k] = isset($got[$k]) ? $got[$k] . ', ' . trim($p[1]) : trim($p[1]);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($h, string $piece) use (&$text, $limit): int {
                if (strlen($text) + strlen($piece) > $limit) {
                    return 0; // ends the transfer with an error
                }
                $text .= $piece;
                return strlen($piece);
            },
        ] + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
        $ok = curl_exec($h);
        $status = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        $error = curl_error($h);
        unset($h); // the handle closes itself: closing it by hand does nothing since PHP 8.0, and PHP 8.5 deprecates it
        if ($ok === false) {
            throw new \RuntimeException("request failed: $error");
        }
        return ['status' => $status, 'headers' => $got, 'text' => $text, 'json' => json_decode($text, true, 64)];
    }

    /** A JSON object at a URL: 200 only, no redirect. */
    public function document(string $url): array
    {
        $r = $this->request($url, 'GET', ['accept' => 'application/json']);
        if ($r['status'] !== 200 || !is_array($r['json']) || !str_starts_with(ltrim($r['text']), '{') || !preg_match('#^application/([\w.-]+\+)?json\b#i', $r['headers']['content-type'] ?? '')) {
            throw new \RuntimeException('no JSON document at ' . parse_url($url, PHP_URL_HOST));
        }
        return $r['json'];
    }

    public static function retryAfter(array $headers): int
    {
        $v = trim($headers['retry-after'] ?? '');
        if (preg_match('/^\d{1,9}$/D', $v)) {
            return (int) $v;
        }
        $at = strtotime($v);
        return $at === false ? 0 : max(0, $at - Util::now());
    }
}
