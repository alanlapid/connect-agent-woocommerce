<?php
declare(strict_types=1);

namespace Xac\Wp;

use Xac\Jose;
use Xac\Kit;

defined('ABSPATH') || exit;

final class Plugin
{
    private static ?Kit $kit = null;

    public static function activate(): void
    {
        DbStore::install();
        update_option('xac_wc_db', '1');
        if (extension_loaded('openssl') && extension_loaded('sodium')) { // else the settings page says what is missing
            self::key();
        }
        Account::endpoint();
        flush_rewrite_rules();
        update_option('xac_wc_welcome', '1', false);
        if (!wp_next_scheduled('xac_wc_tick')) {
            wp_schedule_event(time() + 60, 'hourly', 'xac_wc_tick');
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook('xac_wc_tick');
        wp_clear_scheduled_hook('xac_wc_renew');
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], 'connect-agent');
        }
        delete_option('xac_wc_db');
        flush_rewrite_rules();
    }

    public static function settings(): array
    {
        $s = get_option('xac_wc_settings');
        // The drafts for version 0.2 are all off until the shop turns them on: without them this is a site of v0.1.
        return (is_array($s) ? $s : []) + ['actions' => ShopActions::ALL, 'statuses' => ['on-hold', 'processing', 'completed', 'cancelled', 'refunded'], 'notes' => true, 'providers' => [],
            'proofs' => '', 'receipts' => false, 'notices' => false, 'bell' => false, 'sign' => '', 'playbook' => ['inform' => false, 'ask' => false, 'offer' => false]];
    }

    /** The https origin of the shop. On a developer's machine, XAC_WC_LOCAL in wp-config.php stands in for it. */
    public static function local(): ?array
    {
        return defined('XAC_WC_LOCAL') && wp_get_environment_type() === 'local' ? XAC_WC_LOCAL : null;
    }

    public static function origin(): string
    {
        $u = wp_parse_url(self::local()['origin'] ?? home_url());
        return 'https://' . strtolower($u['host'] ?? '') . (isset($u['port']) && $u['port'] !== 443 ? ':' . $u['port'] : '');
    }

    /** Why the plugin cannot work on this site, or null. */
    public static function problem(): ?string
    {
        foreach (['curl', 'intl', 'mbstring', 'openssl', 'sodium'] as $extension) {
            if (!extension_loaded($extension)) {
                return "PHP needs the $extension extension.";
            }
        }
        if (!get_option('permalink_structure')) {
            return 'Choose pretty permalinks in Settings > Permalinks.';
        }
        if (self::local()) {
            return null;
        }
        $u = wp_parse_url(home_url());
        if (($u['scheme'] ?? '') !== 'https') {
            return 'Your site address must start with https://.';
        }
        if (trim($u['path'] ?? '', '/') !== '') {
            return 'WordPress must be at the root of the domain, not in a folder.';
        }
        return null;
    }

    /** The private key of the shop, made once. It is stored encrypted. */
    private static function key(): array
    {
        $sealed = get_option('xac_wc_key');
        $key = is_string($sealed) ? DbStore::open($sealed) : null;
        if ($key) {
            return $key;
        }
        $made = Jose::newKey();
        if (is_string($sealed)) {
            delete_option('xac_wc_key'); // the salts changed: the old one cannot be read any more
        }
        add_option('xac_wc_key', DbStore::seal($made), '', false);
        return DbStore::open((string) get_option('xac_wc_key')) ?? $made;
    }

    public static function kit(): Kit
    {
        return self::$kit ??= new Kit([
            'origin' => self::origin(),
            'name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES) ?: (string) wp_parse_url(home_url(), PHP_URL_HOST),
            'key' => self::key(),
            'store' => new DbStore(),
            'account' => static fn (): ?string => get_current_user_id() ? (string) get_current_user_id() : null,
            'actions' => ShopActions::enabled(array_merge(self::settings()['actions'], ShopPlaybook::offers(self::settings()) ? ['keep_order'] : [])),
            'modules' => self::modules(self::settings()),
            'updated' => [Notifications::class, 'updated'],
            'ended' => static function (array $news): bool {
                if (empty($news['reconnected'])) { // what was said to an agent goes with its connection [6.5]
                    self::forget($news['account']);
                }
                return true;
            },
            'providers' => self::settings()['providers'],
            'after' => (string) (wp_parse_url(wc_get_account_endpoint_url(Account::SLUG), PHP_URL_PATH) ?: '/') . self::query(wc_get_account_endpoint_url(Account::SLUG)),
            'local' => self::local(),
            'connected' => [self::class, 'connected'],
            'disconnected' => static fn (string $account) => self::forget($account),
            'extra' => static fn (array $post): bool => isset($post['_xac']) && (bool) wp_verify_nonce((string) $post['_xac'], 'xac_wc_form'),
        ] );
    }

    /** The drafts for v0.2 that these settings turn on, as the Kit takes them. */
    public static function modules(array $s): array
    {
        return ['playbook' => ShopPlaybook::document($s), 'bell' => !empty($s['bell']), 'proofs' => in_array($s['proofs'], ['requested', 'required'], true) ? $s['proofs'] : null,
            'receipts' => !empty($s['receipts']), 'notices' => !empty($s['notices']), 'messageProofs' => in_array($s['sign'], ['sign', 'promise'], true) ? $s['sign'] : null];
    }

    /** A new connection: what was said to the agent before goes, and the person is told what they should know about this one. */
    public static function connected(array $c): void
    {
        self::forget($c['account']);
        $notes = array_values(array_filter([!empty($c['addressChanged']) ? 'address' : null, !empty($c['keyChanged']) ? 'key' : null, ($c['noActions'] ?? null) === 'proof' ? 'proof' : null]));
        if ($notes) {
            update_user_meta((int) $c['account'], '_xac_wc_notice', $notes);
        }
        // A changed key is a risk event: the holder hears of it by a channel that the provider does not control [0001, 5].
        $user = !empty($c['keyChanged']) ? get_userdata((int) $c['account']) : null;
        if ($user && $user->user_email) {
            $shop = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
            wp_mail($user->user_email, sprintf('%s: your agent was connected again with another passkey', $shop),
                sprintf("An agent was connected to your account at %s again, and the passkey that approves its requests is not the one from before.\n\nIf you did this, for example from a new device, there is nothing to do.\nIf you did not, open My account > Your agent and press Disconnect:\n%s\n", $shop, wc_get_account_endpoint_url(Account::SLUG)));
        }
    }

    private static function query(string $url): string
    {
        $q = wp_parse_url($url, PHP_URL_QUERY);
        return $q ? "?$q" : '';
    }

    public static function boot(): void
    {
        if (!class_exists('WooCommerce')) {
            return;
        }
        Admin::hooks();
        if (self::problem()) {
            return;
        }
        // A site of a network where the plugin was activated for all, or made afterwards.
        if (get_option('xac_wc_db') !== '1') {
            DbStore::install();
            update_option('xac_wc_db', '1');
            add_action('init', 'flush_rewrite_rules', 100);
        }
        if (!wp_next_scheduled('xac_wc_tick')) {
            wp_schedule_event(time() + 60, 'hourly', 'xac_wc_tick');
        }
        add_action('init', [self::class, 'serve'], 99);
        add_action('xac_wc_tick', [self::class, 'tick']);
        add_action('xac_wc_renew', [self::class, 'tick']);
        $gone = static function (int $id): void {
            self::kit()->disconnect((string) $id);
            self::forget((string) $id);
        };
        add_action('delete_user', $gone);
        add_action('wpmu_delete_user', $gone);
        add_filter('wp_privacy_personal_data_erasers', static function (array $erasers): array {
            $erasers['connect-agent'] = ['eraser_friendly_name' => 'Connect Agent', 'callback' => static function (string $email) use ($gone): array {
                $user = get_user_by('email', $email);
                if ($user) {
                    $gone($user->ID);
                }
                return ['items_removed' => (bool) $user, 'items_retained' => false, 'messages' => [], 'done' => true];
            }];
            return $erasers;
        });
        Account::hooks();
        Notifications::hooks();
        Orders::hooks();
    }

    /** What was said to an agent goes with its connection [6.5]. */
    public static function forget(string $account): void
    {
        delete_user_meta((int) $account, '_xac_wc_messages');
        delete_user_meta((int) $account, '_xac_wc_notice');
    }

    public static function tick(): void
    {
        self::kit()->tick();
        DbStore::sweep();
    }

    /** Answers the protocol's addresses before WordPress looks for a page. */
    public static function serve(): void
    {
        // wp_magic_quotes() added slashes to $_SERVER and $_POST
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';
        $path = explode('?', $uri, 2)[0];
        if ($path !== '/mcp' && !str_starts_with($path, '/agent/') && !str_starts_with($path, '/.well-known/agent-client/')) {
            return;
        }
        $kit = self::kit();
        if (!$kit->handles($path)) {
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_') && is_string($v)) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = wp_unslash($v);
            }
        }
        // Some servers hand these over under other names.
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = wp_unslash($_SERVER['CONTENT_TYPE']);
        }
        if (empty($headers['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        }
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $limit = Kit::bodyLimit($path);
        $body = $method === 'POST' && $limit ? (string) file_get_contents('php://input', false, null, 0, $limit + 1) : '';
        $kit->handle($method, $path, (string) (explode('?', $uri, 2)[1] ?? ''), $headers, $body, array_filter(wp_unslash($_POST), 'is_string'));
        exit;
    }
}
