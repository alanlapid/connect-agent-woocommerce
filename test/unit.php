<?php
// php test/unit.php /path/to/xagentconnect
declare(strict_types=1);
foreach (['Support', 'Versions', 'Jose', 'Http', 'Discovery', 'Schema'] as $f) {
    require __DIR__ . "/../connect-agent-for-woocommerce/includes/core/$f.php";
}
use Xac\{Discovery, Http, Jose, Schema, Util};

$count = 0;
$failed = 0;
function ok(bool $c, string $what): void
{
    global $count, $failed;
    $count++;
    if (!$c) {
        $failed++;
        echo "FAIL $what\n";
    }
}

// PHP 8.5 deprecates curl_close(), which has done nothing since 8.0.
ok(!str_contains((string) file_get_contents(__DIR__ . '/../connect-agent-for-woocommerce/includes/core/Http.php'), 'curl_close('), 'no curl_close()');

$vectors = json_decode(file_get_contents(($argv[1] ?? '../xagentconnect') . '/conformance/vectors/handles.json'), true);
foreach ($vectors['valid'] ?? [] as $v) {
    $input = $v['input'] ?? $v[0];
    $want = $v['handle'] ?? $v['normalized'] ?? $v['output'] ?? $v[1];
    try {
        ok(Discovery::normalize($input)['handle'] === $want, "handle $input");
    } catch (InvalidArgumentException) {
        ok(false, "handle refused: $input");
    }
}
foreach ($vectors['invalid'] ?? [] as $v) {
    $input = is_array($v) ? $v['input'] : $v;
    try {
        Discovery::normalize($input);
        ok(false, 'handle accepted: ' . json_encode($input));
    } catch (InvalidArgumentException) {
        ok(true, '');
    }
}

foreach (['8.8.8.8' => true, '93.184.216.34' => true, '2606:4700::1111' => true, '127.0.0.1' => false, '10.1.2.3' => false, '172.31.0.1' => false, '192.168.1.1' => false, '169.254.169.254' => false, '100.64.0.1' => false, '0.0.0.0' => false, '224.0.0.1' => false,
    '::1' => false, '::' => false, 'fe80::1' => false, 'fd00::1' => false, '::ffff:127.0.0.1' => false, '64:ff9b::7f00:1' => false, '2002:7f00:1::' => false, '2001:db8::1' => false, 'not an address' => false] as $ip => $want) {
    ok(Http::isPublic((string) $ip) === $want, "address $ip");
}
foreach (['http://example.com/', 'https://user@example.com/', 'file:///etc/passwd', 'https://127.0.0.1/', 'https://localhost/', 'https://[::1]/'] as $url) {
    try {
        (new Http())->request($url);
        ok(false, "fetched $url");
    } catch (RuntimeException $e) {
        ok(str_starts_with($e->getMessage(), 'refused'), "refused $url: {$e->getMessage()}");
    }
}

$a = Jose::newKey();
$b = Jose::newKey();
for ($i = 0; $i < 200; $i++) { // signatures with short r or s must survive the DER conversions
    $t = Jose::sign($a, 'x+jwt', ['n' => $i]);
    if (!Jose::verifiedBy($t, [$a['jwk']])) {
        ok(false, "signature $i");
    }
}
$t = Jose::sign($a, 'x+jwt', ['n' => 1]);
ok(Jose::verifiedBy($t, [$a['jwk']]), 'verifies');
ok(!Jose::verifiedBy($t, [$b['jwk']]), 'another key');
[$h, $c, $s] = explode('.', $t);
ok(!Jose::verifiedBy("$h." . Util::b64('{"n":2}') . ".$s", [$a['jwk']]), 'changed claims');
ok(!Jose::verifiedBy(Util::b64('{"alg":"none","kid":"' . $a['jwk']['kid'] . '"}') . ".$c.", [$a['jwk']]), 'alg none');
ok(Jose::providerKeys([$a['jwk'] + ['d' => 'x']]) === [], 'a private key does not count');

$schema = ['type' => 'object', 'properties' => ['order_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,12}$']], 'required' => ['order_id'], 'additionalProperties' => false];
$args = static fn (string $j) => Schema::problem($schema, json_decode($j));
ok($args('{"order_id":"12"}') === null, 'good arguments');
foreach (['{}', '[]', '{"order_id":12}', '{"order_id":"12\n"}', '{"order_id":"x"}', '{"order_id":"1","more":1}', 'null'] as $bad) {
    ok($args($bad) !== null, "bad arguments $bad");
}
ok(Util::visible("a\u{202E}b\u{200B}") === 'a\u{202e}b\u{200b}', 'invisible characters are written out');

echo "$count checks, $failed failed\n";
exit($failed ? 1 : 0);
