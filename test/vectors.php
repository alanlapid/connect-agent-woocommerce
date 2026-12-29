<?php
// php test/vectors.php /path/to/xagentconnect
// The vectors of the drafts for v0.2 (drafts/v0.2/vectors), run against the code of this plugin: every kind that a site
// answers. Kinds that only a provider answers, and modules this plugin does not have, are counted as skipped, with the reason.
declare(strict_types=1);
foreach (['Support', 'Versions', 'Jose', 'IJson', 'Http', 'Discovery', 'Connections', 'Revocation', 'Proof', 'Receipt', 'OAuth', 'Trust', 'Schema', 'Playbook', 'Lent', 'Inbox', 'Actions', 'Events', 'Kit'] as $f) {
    require __DIR__ . "/../connect-agent-for-woocommerce/includes/core/$f.php";
}
require __DIR__ . '/MemoryStore.php';
use Xac\{Connections, Endings, Events, Grants, Http, IJson, Jose, Lent, OAuth, Playbook, Trust, Util, Versions};

$dir = ($argv[1] ?? '../xagentconnect') . '/drafts/v0.2/vectors';
$read = static fn (string $f) => json_decode(file_get_contents("$dir/$f-cases.json"), true, 512, JSON_THROW_ON_ERROR);
$count = ['pass' => 0, 'fail' => 0];
$skipped = [];
$check = static function (string $id, string $name, mixed $got, mixed $want) use (&$count): void {
    $same = IJson::stable($got) === IJson::stable($want);
    $count[$same ? 'pass' : 'fail']++;
    if (!$same) {
        echo "FAIL $id $name\n  got  " . json_encode($got) . "\n  want " . json_encode($want) . "\n";
    }
};
$skip = static function (string $why, int $n = 1) use (&$skipped): void {
    $skipped[$why] = ($skipped[$why] ?? 0) + $n;
};

/** A site as the vectors give it: a store with its connections, and the provider's keys already read. */
$site = static function (array $given, int $now, array $usedJti, string $clientId): array {
    Util::$now = $now;
    $store = new MemoryStore();
    $http = new Http();
    $grants = new Grants($store);
    $connections = new Connections($store, static function (array $v) use ($grants): void {
        $grants->end($v);
    });
    $trust = new Trust($store, new Xac\Discovery($http), $http, $connections);
    $p = $given['provider'];
    $keys = Jose::providerKeys($p['keys']);
    $store->create('keys', Util::sha256($p['issuer']), ['at' => $now, 'keys' => $keys, 'endorsements' => []], null, $now + 3600);
    foreach ($given['connections'] as $n => $c) {
        $value = ['iss' => $c['iss'], 'sub' => $c['sub'], 'account' => "account-$n", 'handle' => "h$n@provider.example", 'version' => $c['version'] ?? '0.1', 'scopes' => ['openid', 'agent:inbox', 'agent:act'],
            'pinned' => $keys, 'grant' => "grant-$n", 'refreshedAt' => $now, 'maintainAt' => $now + 1000, 'inbox' => 'https://provider.example/a2a', 'tenant' => null, 'access' => 'a', 'refresh' => 'r', 'endpoints' => []] + (isset($c['connection']) ? ['ref' => $c['connection']] : []);
        if ($c['live'] ?? true) {
            $connections->link($value);
        } else {
            $grants->end($value); // a connection that ended, or that a new one replaced
        }
    }
    foreach ($usedJti as $jti) {
        $store->create('jti', Util::sha256(Util::json([$p['issuer'], $jti])), []);
    }
    return [$store, $connections, $grants, $trust];
};

// --- 0013: the version -----------------------------------------------------------------------------------
$v = $read('version');
foreach ($v['cases'] as $c) {
    $in = $c['input'];
    switch ($c['kind']) {
        case 'announce':
            if (array_intersect($in['modules_on'], ['0002', '0005'])) {
                $skip('0013 announce: modules 0002 and 0005 are of a provider or not in this plugin');
                break;
            }
            $check($c['id'], $c['name'], ['versions' => Versions::announced(in_array('0007', $in['modules_on'], true), in_array('0009', $in['modules_on'], true))], $c['expected']);
            break;
        case 'common':
            $check($c['id'], $c['name'], ['version' => Versions::highestCommon($in['provider'], $in['site'])], $c['expected']);
            break;
        case 'id_token':
            $ok = OAuth::sameVersion($in['claims'], $in['asked']);
            $check($c['id'], $c['name'], ['connects' => $ok, 'version' => $ok ? $in['asked'] : null, 'revoke_tokens' => !$ok], $c['expected']);
            break;
        case 'module':
            $names = ['0007' => 'playbook', '0009' => 'bell'];
            if (in_array($in['module'], ['0002', '0005'], true)) {
                $skip('0013 module: 0002 and 0005 are not in this plugin');
            } elseif (isset($names[$in['module']])) {
                $check($c['id'], $c['name'], ['works' => Versions::allows(['version' => $in['version']], $names[$in['module']])], $c['expected']);
            } else {
                $check($c['id'], $c['name'], ['works' => true], $c['expected']); // these relax no rule: the plugin asks no version of them
            }
            break;
        default:
            $skip("0013 {$c['kind']}: a provider answers it");
    }
}

// --- 0009: the ring --------------------------------------------------------------------------------------
$v = $read('bell');
foreach ($v['cases'] as $c) {
    if ($c['kind'] !== 'ring') {
        $skip("0009 {$c['kind']}: a provider answers it");
        continue;
    }
    $in = $c['input'];
    [$store, $connections, , $trust] = $site($v['given'], $in['now'], $in['used_jti'], $v['given']['client_id']);
    $events = new Events($store, $connections, $trust, $v['given']['client_id'], in_array(Events::TASK_UPDATED, $v['given']['site_takes'], true), null);
    $e = $events->authenticate($in['content_type'], $in['body']);
    $check($c['id'], $c['name'], ['status' => $e ? 202 : 400, 'task' => $e['task'] ?? null], $c['expected']);
}

// --- 0003: the end of a connection -------------------------------------------------------------------------
$v = $read('revocation');
$key = Jose::newKey();
foreach ($v['cases'] as $c) {
    $in = $c['input'];
    $clientId = $v['given']['site']['client_id'];
    if ($c['kind'] === 'notice') {
        [$store, $connections, $grants, $trust] = $site($v['given'], $in['now'], $in['used_jti'], $clientId);
        $endings = new Endings($store, $connections, $grants, $clientId, $key, null, static fn (string $m) => null);
        $events = new Events($store, $connections, $trust, $clientId, false, $endings);
        $e = $events->authenticate('application/secevent+jwt', $in['token']);
        $check($c['id'], $c['name'], ['accepted' => (bool) $e, 'ends' => $e['held']['value']['ref'] ?? null], $c['expected']);
        if ($e) { // and it does end that one, and no other
            $ack = Jose::decode($endings->answer($e))['claims'];
            $left = array_values(array_filter(array_map(static fn ($x) => $connections->get(Connections::id($x['iss'], $x['sub']))['value']['ref'] ?? null, $v['given']['connections'])));
            $want = array_values(array_unique(array_filter(array_map(static fn ($x) => $x['live'] && $x['connection'] !== $c['expected']['ends'] ? $x['connection'] : null, $v['given']['connections']))));
            $check($c['id'], $c['name'] . ' (what is left, and the answer names it)', [array_values(array_unique($left)), $ack['connection'], Jose::verifiedBy($endings->answer($e), [$key['jwk']])], [$want, $c['expected']['ends'], true]);
        }
    } elseif ($c['kind'] === 'status') {
        [$store, $connections, $grants, $trust] = $site($v['given'], 1798200000, [], $clientId);
        $live = $connections->get(Connections::id('https://provider.example', $v['given']['sub']));
        $value = $live['value'];
        $keyOf = static fn (string $a) => Util::sha256(Util::json([$value['iss'], $value['sub'], $a]));
        $record = static function (string $approval, string $effect) use ($store, $keyOf, $value, $grants): void {
            $base = ['what' => 'w', 'name' => 'x', 'account' => $value['account'], 'since' => Util::now(), 'grant' => $value['grant'], 'gid' => Grants::idOf($value)];
            $done = ['result' => ['content' => []]];
            if (!in_array($effect, ['no_record', 'no_record_any_more'], true)) {
                $grants->enter($value, $keyOf($approval), $approval);
                $store->create('approval', $keyOf($approval), $base + match ($effect) { 'taken' => $done + ['effect' => 'done'], 'prevented' => $done + ['effect' => 'not_done'], 'waiting_for_confirmation' => $done + ['effect' => 'waiting'], 'unknown' => $done + ['effect' => 'unknown'], 'running' => [] });
                if ($effect !== 'running') {
                    $grants->leave(Grants::idOf($value), $keyOf($approval), $effect === 'waiting_for_confirmation' ? Util::now() + 1000 : null);
                }
            }
        };
        foreach ($in['actions'] as $a) {
            $record($a['approval_id'], $a['effect']);
        }
        if ($in['other_work'] === 'running') {
            $record('another-one', 'running');
        }
        $endings = new Endings($store, $connections, $grants, $clientId, $key, null, static fn (string $m) => null);
        $ack = Jose::decode($endings->answer(['held' => $live, 'notice' => ['connection' => $value['ref'], 'revocationId' => 'rv', 'approvals' => array_column($in['actions'], 'approval_id'), 'jti' => 'j',
            'revokedAt' => Util::now() - (in_array('no_record_any_more', array_column($in['actions'], 'effect'), true) ? 4 * 86400 : 0)]]))['claims'];
        $check($c['id'], $c['name'], ['status' => $ack['status'], 'actions' => $ack['actions']], $c['expected']);
    } else {
        $skip("0003 {$c['kind']}: a provider answers it");
    }
}

// --- 0007: the playbook, as this plugin reads its own, and what is lent ---------------------------------------
$v = $read('playbook');
foreach ($v['cases'] as $c) {
    $in = $c['input'];
    if ($c['kind'] === 'playbook') {
        try {
            $doc = json_decode(json_encode(IJson::parse($in['document'], 16)), true);
            $problem = Playbook::problem($doc, $v['given']['client_id']);
        } catch (Throwable $e) {
            $problem = $e->getMessage();
        }
        $check($c['id'], $c['name'], ['accepted' => $problem === null] + ($problem === null ? ['offered' => array_map(static fn ($e) => $e['move'] . ':' . $e['category'], Playbook::known($doc))] : ['offered' => $c['expected']['offered'] ?? []]), $c['expected']);
    } elseif ($c['kind'] === 'value') {
        $check($c['id'], $c['name'], ['accepted' => Playbook::valueProblem($in['datum'], $in['value']) === null], $c['expected']);
    } elseif ($c['kind'] === 'lent') {
        Util::$now = $in['now'];
        $until = Lent::until(['operation' => $in['asked']['operation_id'], 'revision' => $in['asked']['revision'], 'datum' => $in['asked']['datum'], 'keepUntil' => strtotime($in['asked']['keep_until'])], $in['agent_lent_datum']);
        $check($c['id'], $c['name'], ['kept' => $until !== null, 'delete_at' => $until === null ? null : gmdate('Y-m-d\TH:i:s\Z', $until)], $c['expected']);
    } else {
        $skip("0007 {$c['kind']}: a provider answers it");
    }
}

// --- 0011: what this site signs is what a provider recomputes -------------------------------------------------
$v = $read('message-proof');
$check('0011', 'the canonical bytes of the text', Util::sha256($v['content']['canonical']), $v['content']['sha256']);
foreach ($v['cases'] as $c) {
    $want = $c['expected']['holds'] ? 'same' : (['content' => 'other', 'i-json' => 'refused'][$c['expected']['failed_check']] ?? 'same');
    try {
        $m = IJson::parse($c['message']);
        $signed = Jose::decode($c['proof'])['claims']['content_sha256'] ?? null;
        $got = Util::sha256(IJson::messageContent($m->parts, $m->metadata->agent_move ?? null)) === $signed ? 'same' : 'other';
    } catch (Throwable) {
        $got = 'refused';
    }
    $check('0011-' . $c['id'], $c['name'], $got, $want);
}

Util::$now = null;
foreach ($skipped as $why => $n) {
    echo "skipped $n: $why\n";
}
echo "vectors: {$count['pass']} passed, {$count['fail']} failed, " . array_sum($skipped) . " skipped\n";
exit($count['fail'] ? 1 : 0);
