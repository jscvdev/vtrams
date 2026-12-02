<?php

declare(strict_types=1);

require_once __DIR__ . '/request_cache.inc.php';

const SCHEMA_CACHE_NS = 'schema';

/**
 * @return non-empty-string|null
 */
function schema_sanitize_table_name(string $table): ?string
{
    $safe = preg_replace('/[^a-zA-Z0-9_]/', '', $table) ?? '';

    return ($safe !== '' && $safe === $table) ? $safe : null;
}

function schema_table_exists(PDO $pdo, string $table): bool
{
    $safe = schema_sanitize_table_name($table);
    if ($safe === null) {
        return false;
    }

    return (bool) RequestCache::remember(SCHEMA_CACHE_NS, 'exists:' . $safe, static function () use ($pdo, $safe): bool {
        try {
            $stmt = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($safe));

            return $stmt && $stmt->rowCount() > 0;
        } catch (Throwable) {
            return false;
        }
    });
}

/**
 * @return array<string, bool> column name => true
 */
function schema_table_column_map(PDO $pdo, string $table): array
{
    $safe = schema_sanitize_table_name($table);
    if ($safe === null) {
        return [];
    }

    return RequestCache::remember(SCHEMA_CACHE_NS, 'columns:' . $safe, static function () use ($pdo, $safe): array {
        $map = [];
        try {
            $stmt = $pdo->query('SHOW COLUMNS FROM `' . $safe . '`');
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            foreach ($rows as $row) {
                if (isset($row['Field'])) {
                    $map[(string) $row['Field']] = true;
                }
            }
        } catch (Throwable) {
            $map = [];
        }

        return $map;
    });
}

function schema_table_has_column(PDO $pdo, string $table, string $column): bool
{
    return isset(schema_table_column_map($pdo, $table)[$column]);
}

/**
 * @return array<string, array<string, mixed>> Field => SHOW COLUMNS row
 */
function schema_table_column_defs(PDO $pdo, string $table): array
{
    $safe = schema_sanitize_table_name($table);
    if ($safe === null) {
        return [];
    }

    return RequestCache::remember(SCHEMA_CACHE_NS, 'coldefs:' . $safe, static function () use ($pdo, $safe): array {
        $defs = [];
        try {
            $stmt = $pdo->query('SHOW COLUMNS FROM `' . $safe . '`');
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            foreach ($rows as $row) {
                if (isset($row['Field'])) {
                    $defs[(string) $row['Field']] = $row;
                }
            }
        } catch (Throwable) {
            $defs = [];
        }

        return $defs;
    });
}

function schema_column_mysql_type(PDO $pdo, string $table, string $column): string
{
    $defs = schema_table_column_defs($pdo, $table);

    return strtolower(trim((string) ($defs[$column]['Type'] ?? '')));
}

function schema_column_is_varchar(PDO $pdo, string $table, string $column, int $length): bool
{
    return schema_column_mysql_type($pdo, $table, $column) === 'varchar(' . $length . ')';
}

function schema_index_exists(PDO $pdo, string $table, string $indexName): bool
{
    $safe = schema_sanitize_table_name($table);
    $index = schema_sanitize_table_name($indexName);
    if ($safe === null || $index === null) {
        return false;
    }

    $indexes = RequestCache::remember(SCHEMA_CACHE_NS, 'indexes:' . $safe, static function () use ($pdo, $safe): array {
        $found = [];
        try {
            $stmt = $pdo->query('SHOW INDEX FROM `' . $safe . '`');
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            foreach ($rows as $row) {
                $name = (string) ($row['Key_name'] ?? '');
                if ($name !== '') {
                    $found[$name] = true;
                }
            }
        } catch (Throwable) {
            $found = [];
        }

        return $found;
    });

    return isset($indexes[$index]);
}

function schema_invalidate_table(string $table): void
{
    $safe = schema_sanitize_table_name($table);
    if ($safe === null) {
        return;
    }

    RequestCache::forget(SCHEMA_CACHE_NS, 'exists:' . $safe);
    RequestCache::forget(SCHEMA_CACHE_NS, 'columns:' . $safe);
    RequestCache::forget(SCHEMA_CACHE_NS, 'coldefs:' . $safe);
    RequestCache::forget(SCHEMA_CACHE_NS, 'indexes:' . $safe);
}
