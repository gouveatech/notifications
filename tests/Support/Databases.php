<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use GouveaTech\Notifications\Persistence\PdoNotificationSchema;
use PDO;

/**
 * Test databases. SQLite runs everywhere; MySQL and PostgreSQL come from NOTIFICATIONS_TEST_* variables (the CI
 * services job). Each test gets its own random table prefix and drops its tables afterwards. Synthetic data only.
 */
final class Databases
{
    private function __construct()
    {
    }

    public static function sqlite(?string $file = null): PDO
    {
        $pdo = new PDO('sqlite:' . ($file ?? ':memory:'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
        $pdo->exec('PRAGMA busy_timeout = 10000');

        return $pdo;
    }

    /** @param array<int, mixed> $options */
    public static function service(string $driver, array $options = []): PDO
    {
        $prefix = 'NOTIFICATIONS_TEST_' . strtoupper($driver) . '_';
        $dsn = getenv($prefix . 'DSN');
        if (!is_string($dsn) || $dsn === '') {
            throw new \RuntimeException($prefix . 'DSN is not set: the integration suite needs the real database services.');
        }
        $user = getenv($prefix . 'USER');
        $password = getenv($prefix . 'PASSWORD');

        return new PDO($dsn, is_string($user) ? $user : null, is_string($password) ? $password : null,
            array_replace([PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION], $options));
    }

    public static function prefix(): string
    {
        return 't' . bin2hex(random_bytes(4)) . '_';
    }

    public static function install(PDO $pdo, string $prefix): void
    {
        PdoNotificationSchema::install($pdo, $prefix);
    }

    public static function drop(PDO $pdo, string $prefix): void
    {
        foreach (['inbox', 'preferences', 'recipient_locales', 'deliveries'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $prefix . $table);
        }
    }
}
