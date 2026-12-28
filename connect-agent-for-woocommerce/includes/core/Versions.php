<?php
/** The versions of the specification this site speaks [2.1]. "0.2" is v0.1 plus optional modules, a draft: proposal 0013. */
declare(strict_types=1);

namespace Xac;

final class Versions
{
    /** The versions in which each module may work. A later version is added here on purpose, never by being higher. */
    private const MODULES = ['playbook' => ['0.2'], 'bell' => ['0.2']];

    /**
     * What a site announces and accepts. 0.2 only when a module that needs it is on [0013, 3]: 0.2 by itself adds
     * nothing, and a connection should not carry the number of a draft that it does not use. 0.1 is always announced.
     */
    public static function announced(bool $playbook, bool $bell): array
    {
        return $playbook || $bell ? ['0.1', '0.2'] : ['0.1'];
    }

    /** Number by number, so 0.10 is higher than 0.9. */
    private static function higher(string $a, string $b): int
    {
        [$x, $y] = [array_map('intval', explode('.', $a)), array_map('intval', explode('.', $b))];
        return ($x[0] <=> $y[0]) ?: (($x[1] ?? 0) <=> ($y[1] ?? 0));
    }

    /** The highest version that both speak, or null: then no connection starts. $offered: whatever the provider published. */
    public static function highestCommon(mixed $offered, array $mine): ?string
    {
        if (!is_array($offered)) {
            return null;
        }
        $both = array_values(array_filter($mine, static fn (string $v) => in_array($v, $offered, true)));
        usort($both, self::higher(...));
        return $both ? $both[count($both) - 1] : null;
    }

    /**
     * May this module work on this connection? It relaxes a rule of v0.1, so only under a version that says so, and never
     * because the version is unknown or newer [0013, 2]. The version belongs to the connection: one made before has to be made again.
     */
    public static function allows(?array $connection, string $module): bool
    {
        return in_array($connection['version'] ?? null, self::MODULES[$module] ?? [], true);
    }
}
