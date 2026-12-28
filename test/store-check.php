<?php
// wp eval-file test/store-check.php : the promises of the database store, against the real database.
$s = new Xac\Wp\DbStore();
$bad = 0;
$ok = function (bool $c, string $what) use (&$bad) {
    if (!$c) { $bad++; echo "FAIL $what\n"; }
};
$k = 'check';
$id = 'c-' . wp_generate_password(20, false);
$ok($s->get($k, $id) === null, 'missing is null');
$ok($s->create($k, $id, ['t' => 'ñ', 'l' => [null, 1.5]]), 'create');
$ok(!$s->create($k, $id, []), 'create twice');
$r = $s->get($k, $id);
$ok($r['value']['t'] === 'ñ' && $r['value']['l'] === [null, 1.5], 'value comes back');
$ok($s->replace($k, $id, $r['version'], ['i' => 1]), 'replace');
$ok(!$s->replace($k, $id, $r['version'], []), 'old version refused');
$ok($s->take($k, $id) === ['i' => 1] && $s->take($k, $id) === null, 'take once');
$s->create($k, $id, [], null, time() - 1);
$ok($s->get($k, $id) === null, 'expired is gone');
$ok($s->create($k, $id, [], time() - 5), 'expired id can be used again');
$ok(in_array($id, array_column($s->due($k, time(), 100), 'id'), true), 'due finds it');
$ok(!in_array($id, array_column($s->due($k, time() - 100, 100), 'id'), true), 'not due yet');
$r = $s->get($k, $id);
$s->replace($k, $id, $r['version'], [], null, time() - 1);
$ok($s->get($k, $id) === null, 'expire at once');
global $wpdb;
$s->create($k, $id . 'x', ['secret' => 'refresh-token-value']);
$ok(!str_contains((string) $wpdb->get_var($wpdb->prepare('SELECT value FROM ' . Xac\Wp\DbStore::table() . ' WHERE id = %s', $id . 'x')), 'refresh-token'), 'stored encrypted');
$wpdb->query($wpdb->prepare('DELETE FROM ' . Xac\Wp\DbStore::table() . ' WHERE kind = %s', $k));
// Every playbook the settings screen can produce is one a provider accepts [proposal 0007, 2].
foreach ([[1, 0, 0], [0, 1, 0], [0, 0, 1], [1, 1, 1]] as [$i, $q, $f]) {
    $doc = Xac\Wp\ShopPlaybook::document(['actions' => Xac\Wp\ShopActions::ALL, 'playbook' => ['inform' => $i, 'ask' => $q, 'offer' => $f]]);
    $client = 'https://shop.example/.well-known/agent-client/client.json';
    $ok($doc !== null && Xac\Playbook::problem(['playbook_version' => Xac\Playbook::VERSION, 'client_id' => $client] + $doc, $client) === null, "playbook $i$q$f is valid");
}
$ok(Xac\Wp\ShopPlaybook::document(['actions' => ['order_status'], 'playbook' => ['inform' => 0, 'ask' => 0, 'offer' => 1]]) === null, 'no proposal without request_cancellation');
$ok(Xac\Wp\ShopPlaybook::document(['actions' => [], 'playbook' => ['inform' => 1, 'ask' => 1, 'offer' => 1]]) === null, 'no playbook without actions');
echo $bad ? "$bad failed\n" : "store: ok\n";
