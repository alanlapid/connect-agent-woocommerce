<?php
// php test/review.php : what the security review of 0.2.0 added to the core, without a network.
declare(strict_types=1);
foreach (['Support', 'Versions', 'Jose', 'IJson', 'Http', 'Discovery', 'Connections', 'Revocation', 'Proof', 'Receipt', 'OAuth', 'Trust', 'Schema', 'Playbook', 'Lent', 'Inbox', 'Actions', 'Events', 'Kit'] as $f) {
    require __DIR__ . "/../connect-agent-for-woocommerce/includes/core/$f.php";
}
require __DIR__ . '/MemoryStore.php';
use Xac\{Connections, Events, Http, Jose, Trust, Util};

$bad = 0;
$n = 0;
$ok = static function (bool $c, string $what) use (&$bad, &$n): void {
    $n++;
    if (!$c) {
        $bad++;
        echo "FAIL $what\n";
    }
};

// --- the ring [0009]: only the agent that the account shows now makes the site look -------------------------
$now = Util::$now = 1798200000;
$client = 'https://shop.example/.well-known/agent-client/client.json';
$iss = 'https://provider.example';
$provider = Jose::newKey();
$store = new MemoryStore();
$http = new Http();
$connections = new Connections($store);
$trust = new Trust($store, new Xac\Discovery($http), $http, $connections);
$store->create('keys', Util::sha256($iss), ['at' => $now, 'keys' => [$provider['jwk']], 'endorsements' => []], null, $now + 3600);
$value = static fn (string $sub, string $account, string $version = '0.2') => ['iss' => $iss, 'sub' => $sub, 'account' => $account, 'handle' => "$sub@provider.example", 'version' => $version, 'scopes' => ['openid', 'agent:inbox', 'agent:act'],
    'pinned' => [$provider['jwk']], 'grant' => "grant-$sub", 'refreshedAt' => $now, 'maintainAt' => $now + 1000, 'inbox' => "$iss/a2a", 'tenant' => null, 'access' => 'a', 'refresh' => 'r', 'endpoints' => []];
$connections->link($value('first', 'account-1'));
$connections->link($value('second', 'account-1')); // the same account connects another agent: the first stays on record for a while
$connections->link($value('other', 'account-2'));
$connections->link($value('old', 'account-3', '0.1'));
$events = new Events($store, $connections, $trust, $client, true, null);
$ring = static fn (string $sub, array $claims = [], ?array $key = null) => Jose::sign($key ?? $provider, 'secevent+jwt', $claims + ['iss' => $iss, 'sub' => $sub, 'aud' => $client, 'iat' => $now, 'jti' => Util::uuid(), 'events' => [Events::TASK_UPDATED => ['task' => 'task-1']]]);
$take = static fn (string $token) => $events->authenticate('application/secevent+jwt', $token);

$ok($connections->get(Connections::id($iss, 'first')) !== null && $connections->ofAccount('account-1')['value']['sub'] === 'second', 'the replaced agent is still on record, and the account shows the new one');
$ok($take($ring('first')) === null, 'a ring of the agent that the account replaced is refused');
$ok(($take($ring('second'))['task'] ?? null) === 'task-1', 'a ring of the agent that the account shows is taken');
$ok(($take($ring('other'))['held']['value']['account'] ?? null) === 'account-2', 'a ring makes the site look for its own account only');
$ok($take($ring('old')) === null, 'a ring on a connection of v0.1 is refused');
$stranger = Jose::newKey();
$stranger['jwk']['kid'] = $provider['jwk']['kid'];
$ok($take($ring('second', [], $stranger)) === null, "a ring signed by another key under the provider's kid is refused");
$once = $ring('second');
$ok($take($once) !== null && $take($once) === null, 'the same ring twice is taken once');
$ok($take($ring('second', ['iat' => $now - 91])) === null && $take($ring('second', ['iat' => $now + 31])) === null, 'a ring from another time is refused');
$ok($take($ring('second', ['aud' => 'https://other.example/.well-known/agent-client/client.json'])) === null, 'a ring for another site is refused');
// 60 in a minute for one connection, and the one after is told to come again (not refused for good): its jti is not spent.
Util::$now = $now += 60;
$store->create('keys', Util::sha256($iss) . 'x', []);
$taken = 0;
for ($i = 0; $i < 60; $i++) {
    $taken += $take($ring('other', ['iat' => $now])) ? 1 : 0;
}
$late = $ring('other', ['iat' => $now]);
$told = null;
try {
    $take($late);
} catch (Xac\XacError $e) {
    $told = $e;
}
$ok($taken === 60 && $told && $told->status === 503 && $told->retryAfter > 0, 'the 61st ring of a minute is told to come later');
$ok(($take($ring('second', ['iat' => $now]))['task'] ?? null) === 'task-1', 'and that does not count against another connection');
Util::$now = $now += 60;
$ok($take($late) !== null, 'the ring that came too soon is taken when it comes again');

Util::$now = null;
echo "$n checks, $bad failed\n";
exit($bad ? 1 : 0);
