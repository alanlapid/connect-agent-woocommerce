# Tests

| What | Command | Needs |
|---|---|---|
| Handles, addresses, signatures, arguments | `php test/unit.php <xagentconnect>` | PHP 8.1 |
| Database store | `wp eval-file test/store-check.php` | the plugin active |
| Whole path in a browser | `node test/e2e.mjs [pictures]` | see the top of the file |
| `xac-check` with a real connection | `node test/check.mjs` | see below |
| The official vectors of the 0.2 drafts | `php test/vectors.php <xagentconnect>` | PHP 8.1 |
| The 0.2 drafts in a browser, turned on from the admin screen | `node test/e2e-02.mjs [pictures]` | as e2e.mjs, and the admin user |
| `xac-check` with the 0.2 drafts on | `node test/check-02.mjs` | as check.mjs; the drafts on, the passkey signature as "requested" |
| `xac-check` on a real connection of 0.2 (nothing written by hand) | `node test/check-02-real.mjs` | as e2e-02.mjs; `ORDER`, `PROOFS=required` or `requested` |
| What the shop starts, and the doorbell, beyond the straight path: the bell off, a question asked twice and declined, the other option of a proposal and none, a proposal sent twice and taken back, a kind turned off, a connection of 0.1 | `node test/e2e-moves.mjs [pictures]` | as e2e-02.mjs; takes about 4 minutes |
| The checks of a ring, without a network | `php test/review.php` | PHP 8.1 |
| Attacks on the 0.2 drafts: forged, repeated and flooding events, hostile and endless replies, a slow provider, the settings without a nonce | `node test/security-02.mjs` | as e2e-02.mjs; takes about 3 minutes |
| Uninstalling leaves nothing: the table, the options, what was kept with customers, and the plugin's tasks in the scheduler | `node test/uninstall.mjs` | `WP`, `WPCLI`; the plugin active, no agent connected |
| A real upgrade from the release before, with an agent connected | `ZIP=new.zip node test/upgrade.mjs` | as e2e-02.mjs; the shop running the old version |

A local shop: WordPress, WooCommerce, pretty permalinks, a customer `ana` / `anapass`, served on 127.0.0.1:8080 by
`PHP_CLI_SERVER_WORKERS=8 php -S` (one worker deadlocks: the provider calls back while the shop waits). The tests call wp-cli with the `php` of the PATH, or with `PHP=` where they take it. In `wp-config.php`:

```php
define('WP_ENVIRONMENT_TYPE', 'local');
define('XAC_WC_LOCAL', ['origin' => 'https://shop.test', 'browser' => 'http://localhost:8080',
  'origins' => ['https://provider.test' => 'http://localhost:4000']]);
```

`XAC_WC_LOCAL` does nothing unless the environment type is `local`. For `check.mjs` use `'origin' => 'https://mystore.test'`
(the demo provider keeps `shop.test` for its own shop) and `'https://provider.test' => 'http://provider.localhost:4000'`.
