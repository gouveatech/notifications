<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Persistence;

use PDO;

/**
 * The tables of the PDO stores, for SQLite, MySQL 8 and PostgreSQL. Nothing here runs by itself: call install()
 * from a migration or a deployment command, or copy statements() into your own migration tool. The stores never
 * execute DDL while handling a request.
 *
 * Tables (default prefix "gtn_"): inbox (in-app notifications), preferences, recipient_locales and deliveries
 * (the delivery ledger). Identifiers use binary collation on MySQL, so "Ana" and "ana" are different recipients,
 * exactly as on SQLite and PostgreSQL.
 */
final class PdoNotificationSchema
{
    private function __construct()
    {
    }

    public static function install(PDO $pdo, string $prefix = 'gtn_'): void
    {
        $dialect = Dialect::of($pdo, $prefix);
        foreach (self::statements($dialect->driver, $prefix) as $statement) {
            Dialect::run($pdo, $statement);
        }
    }

    /** @return list<string> */
    public static function statements(string $driver, string $prefix = 'gtn_'): array
    {
        $big = 'BIGINT';
        $text = $driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT';
        $suffix = $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $inbox = $prefix . 'inbox';
        $preferences = $prefix . 'preferences';
        $locales = $prefix . 'recipient_locales';
        $deliveries = $prefix . 'deliveries';

        $inboxColumns = "id CHAR(32) NOT NULL PRIMARY KEY,
            tenant_key VARCHAR(140) NOT NULL,
            recipient_id VARCHAR(128) NOT NULL,
            notification_id CHAR(36) NOT NULL,
            type VARCHAR(64) NOT NULL,
            category VARCHAR(64) NOT NULL,
            priority VARCHAR(16) NOT NULL,
            title VARCHAR(800) NOT NULL,
            body {$text} NOT NULL,
            action_url VARCHAR(2048) NULL,
            data {$text} NOT NULL,
            created_at {$big} NOT NULL,
            read_at {$big} NULL,
            archived_at {$big} NULL,
            expires_at {$big} NULL";
        $indexes = [
            "{$inbox}_listing" => "{$inbox} (tenant_key, recipient_id, archived_at, created_at, id)",
            "{$inbox}_unread" => "{$inbox} (tenant_key, recipient_id, read_at)",
            "{$inbox}_expiry" => "{$inbox} (expires_at)",
            "{$inbox}_archived" => "{$inbox} (archived_at)",
            "{$deliveries}_updated" => "{$deliveries} (state, updated_at)",
        ];
        $tables = [
            "CREATE TABLE IF NOT EXISTS {$inbox} ({$inboxColumns}" . self::inlineIndexes($driver, $indexes, $inbox) . "){$suffix}",
            "CREATE TABLE IF NOT EXISTS {$preferences} (
                tenant_key VARCHAR(140) NOT NULL,
                recipient_id VARCHAR(128) NOT NULL,
                rule_key VARCHAR(140) NOT NULL,
                enabled SMALLINT NOT NULL,
                updated_at {$big} NOT NULL,
                PRIMARY KEY (tenant_key, recipient_id, rule_key)){$suffix}",
            "CREATE TABLE IF NOT EXISTS {$locales} (
                tenant_key VARCHAR(140) NOT NULL,
                recipient_id VARCHAR(128) NOT NULL,
                locale VARCHAR(35) NOT NULL,
                PRIMARY KEY (tenant_key, recipient_id)){$suffix}",
            "CREATE TABLE IF NOT EXISTS {$deliveries} (
                delivery_id CHAR(32) NOT NULL PRIMARY KEY,
                state VARCHAR(16) NOT NULL,
                token CHAR(32) NULL,
                claimed_until {$big} NULL,
                attempts INTEGER NOT NULL,
                reason VARCHAR(64) NULL,
                reference VARCHAR(255) NULL,
                updated_at {$big} NOT NULL" . self::inlineIndexes($driver, $indexes, $deliveries) . "){$suffix}",
        ];
        if ($driver !== 'mysql') {
            foreach ($indexes as $name => $definition) {
                $tables[] = "CREATE INDEX IF NOT EXISTS {$name} ON {$definition}";
            }
        }

        return $tables;
    }

    /**
     * MySQL has no CREATE INDEX IF NOT EXISTS, so its indexes live inside CREATE TABLE.
     *
     * @param array<string, string> $indexes
     */
    private static function inlineIndexes(string $driver, array $indexes, string $table): string
    {
        if ($driver !== 'mysql') {
            return '';
        }
        $sql = '';
        foreach ($indexes as $name => $definition) {
            if (str_starts_with($definition, $table . ' (')) {
                $sql .= ",\n            INDEX {$name} " . substr($definition, strlen($table) + 1);
            }
        }

        return $sql;
    }
}
