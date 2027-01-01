<?php
namespace Backend\Core;

/**
 * Lightweight per-connection schema capability cache so queries remain
 * backward-compatible before and after incremental migrations.
 */
class SchemaHelper
{
    private static array $tableCache = [];
    private static array $columnCache = [];

    private static function pdoKey(\PDO $pdo): string
    {
        return (string)spl_object_id($pdo);
    }

    public static function hasTable(\PDO $pdo, string $table): bool
    {
        $key = self::pdoKey($pdo) . ':' . $table;
        if (array_key_exists($key, self::$tableCache)) {
            return self::$tableCache[$key];
        }

        try {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?"
            );
            $stmt->execute([$table]);
            $exists = ((int)$stmt->fetchColumn()) > 0;
        } catch (\Throwable $e) {
            $exists = false;
        }

        self::$tableCache[$key] = $exists;
        return $exists;
    }

    public static function hasColumn(\PDO $pdo, string $table, string $column): bool
    {
        $key = self::pdoKey($pdo) . ':' . $table . '.' . $column;
        if (array_key_exists($key, self::$columnCache)) {
            return self::$columnCache[$key];
        }

        try {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?"
            );
            $stmt->execute([$table, $column]);
            $exists = ((int)$stmt->fetchColumn()) > 0;
        } catch (\Throwable $e) {
            $exists = false;
        }

        self::$columnCache[$key] = $exists;
        return $exists;
    }

    public static function clearCache(): void
    {
        self::$tableCache = [];
        self::$columnCache = [];
    }
}
