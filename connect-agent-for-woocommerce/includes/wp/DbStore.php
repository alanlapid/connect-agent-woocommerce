<?php
/** The store, in one table. Values are encrypted: the table holds access and refresh tokens. */
declare(strict_types=1);

namespace Xac\Wp;

use Xac\Store;
use Xac\Util;

defined('ABSPATH') || exit;

final class DbStore implements Store
{
    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'xac_records';
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        dbDelta("CREATE TABLE $table (
  kind varchar(16) NOT NULL,
  id varchar(64) NOT NULL,
  value longtext NOT NULL,
  version bigint(20) NOT NULL,
  at_ts bigint(20) DEFAULT NULL,
  expires bigint(20) DEFAULT NULL,
  PRIMARY KEY  (kind,id),
  KEY due (kind,at_ts)
) {$wpdb->get_charset_collate()};");
    }

    private static function secret(): string
    {
        return hash('sha256', 'xac-store' . wp_salt('auth'), true);
    }

    public static function seal(array $value): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox(Util::json($value), $nonce, self::secret()));
    }

    /** null if it cannot be opened, for example after the salts of the site changed. */
    public static function open(string $sealed): ?array
    {
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::secret());
        $value = $plain === false ? null : json_decode($plain, true);
        return is_array($value) ? $value : null;
    }

    private static function number(?int $v): string
    {
        return $v === null ? 'NULL' : (string) $v;
    }

    public function get(string $kind, string $id): ?array
    {
        global $wpdb;
        $table = self::table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT value, version FROM $table WHERE kind = %s AND id = %s AND (expires IS NULL OR expires > %d)", $kind, $id, time()));
        $value = $row ? self::open($row->value) : null;
        return $value === null ? null : ['value' => $value, 'version' => (int) $row->version];
    }

    public function create(string $kind, string $id, array $value, ?int $at = null, ?int $expiresAt = null): bool
    {
        global $wpdb;
        $table = self::table();
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE kind = %s AND id = %s AND expires IS NOT NULL AND expires <= %d", $kind, $id, time()));
        // A row sealed with salts the site no longer has can never be read or replaced: it goes.
        $sealed = $wpdb->get_var($wpdb->prepare("SELECT value FROM $table WHERE kind = %s AND id = %s", $kind, $id));
        if ($sealed !== null && self::open((string) $sealed) === null) {
            $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE kind = %s AND id = %s AND value = %s", $kind, $id, $sealed));
        }
        // A version starts anywhere, so that a record made again is not mistaken for the one before.
        $done = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (kind, id, value, version, at_ts, expires) VALUES (%s, %s, %s, %d, " . self::number($at) . ', ' . self::number($expiresAt) . ')', $kind, $id, self::seal($value), random_int(1, 1000000000)));
        if ($done === false) {
            throw new \RuntimeException('the store cannot be written');
        }
        return $done === 1;
    }

    public function replace(string $kind, string $id, int $version, array $value, ?int $at = null, ?int $expiresAt = null): bool
    {
        global $wpdb;
        $table = self::table();
        $done = $wpdb->query($wpdb->prepare("UPDATE $table SET value = %s, version = %d, at_ts = " . self::number($at) . ', expires = ' . self::number($expiresAt) . ' WHERE kind = %s AND id = %s AND version = %d AND (expires IS NULL OR expires > %d)', self::seal($value), $version + 1, $kind, $id, $version, time()));
        if ($done === false) {
            throw new \RuntimeException('the store cannot be written');
        }
        return $done === 1;
    }

    public function take(string $kind, string $id): ?array
    {
        global $wpdb;
        $table = self::table();
        $held = $this->get($kind, $id);
        if (!$held) {
            return null;
        }
        $done = $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE kind = %s AND id = %s AND version = %d", $kind, $id, $held['version']));
        return $done === 1 ? $held['value'] : null;
    }

    public function due(string $kind, int $before, int $limit): array
    {
        global $wpdb;
        $table = self::table();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, value, version FROM $table WHERE kind = %s AND at_ts IS NOT NULL AND at_ts <= %d AND (expires IS NULL OR expires > %d) ORDER BY at_ts LIMIT %d", $kind, $before, time(), $limit));
        $out = [];
        foreach ($rows ?: [] as $row) {
            $value = self::open($row->value);
            if ($value !== null) {
                $out[] = ['id' => $row->id, 'value' => $value, 'version' => (int) $row->version];
            }
        }
        return $out;
    }

    public static function sweep(): void
    {
        global $wpdb;
        $table = self::table();
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE expires IS NOT NULL AND expires <= %d", time()));
    }
}
