<?php
// A store in memory, for tests of includes/core without WordPress. Same promises as Xac\Wp\DbStore.
declare(strict_types=1);

final class MemoryStore implements Xac\Store
{
    /** @var array<string, array{value: array, version: int, at: ?int, expiresAt: ?int}> */
    public array $rows = [];
    private int $n = 0;

    private function row(string $kind, string $id): ?array
    {
        $r = $this->rows["$kind $id"] ?? null;
        return $r && ($r['expiresAt'] === null || $r['expiresAt'] > Xac\Util::now()) ? $r : null;
    }

    public function get(string $kind, string $id): ?array
    {
        $r = $this->row($kind, $id);
        return $r ? ['value' => $r['value'], 'version' => $r['version']] : null;
    }

    public function create(string $kind, string $id, array $value, ?int $at = null, ?int $expiresAt = null): bool
    {
        if ($this->row($kind, $id)) {
            return false;
        }
        $this->rows["$kind $id"] = ['value' => json_decode(json_encode($value), true), 'version' => ++$this->n, 'at' => $at, 'expiresAt' => $expiresAt];
        return true;
    }

    public function replace(string $kind, string $id, int $version, array $value, ?int $at = null, ?int $expiresAt = null): bool
    {
        $r = $this->row($kind, $id);
        if (!$r || $r['version'] !== $version) {
            return false;
        }
        $this->rows["$kind $id"] = ['value' => json_decode(json_encode($value), true), 'version' => ++$this->n, 'at' => $at, 'expiresAt' => $expiresAt];
        return true;
    }

    public function take(string $kind, string $id): ?array
    {
        $r = $this->row($kind, $id);
        unset($this->rows["$kind $id"]);
        return $r['value'] ?? null;
    }

    public function due(string $kind, int $before, int $limit): array
    {
        $out = [];
        foreach ($this->rows as $key => $r) {
            [$k, $id] = explode(' ', $key, 2);
            if ($k === $kind && $r['at'] !== null && $r['at'] <= $before && $this->row($k, $id)) {
                $out[] = ['id' => $id, 'value' => $r['value'], 'version' => $r['version']];
            }
        }
        return array_slice($out, 0, $limit);
    }
}
