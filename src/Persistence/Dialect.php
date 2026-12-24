<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Persistence;

use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\Exception\StoreException;
use PDO;

/** The SQL differences between the supported PDO drivers, and the shared statement helpers of the PDO stores. */
final class Dialect
{
    private function __construct(public readonly string $driver, public readonly string $prefix)
    {
    }

    public static function of(PDO $pdo, string $prefix): self
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,23}\z/D', $prefix) !== 1) {
            throw new ConfigurationException('Table prefixes must be 1 to 24 lowercase letters, digits or "_", starting with a letter.');
        }
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!is_string($driver) || !in_array($driver, ['sqlite', 'mysql', 'pgsql'], true)) {
            throw new ConfigurationException('The notification stores support the sqlite, mysql and pgsql PDO drivers.');
        }
        if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new ConfigurationException('The notification stores need a PDO connection in PDO::ERRMODE_EXCEPTION mode.');
        }

        return new self($driver, $prefix);
    }

    public function table(string $name): string
    {
        return $this->prefix . $name;
    }

    /**
     * An insert that does nothing when the primary key already exists. Callers must not use rowCount() as proof
     * of insertion on MySQL because PDO::MYSQL_ATTR_FOUND_ROWS can report a matched no-op as one row.
     *
     * @param list<string> $columns
     */
    public function insertIgnore(string $table, array $columns, string $key): string
    {
        $placeholders = implode(', ', array_map(static fn (string $column): string => ':' . $column, $columns));
        $list = implode(', ', $columns);

        return match ($this->driver) {
            'mysql' => sprintf('INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s = %s', $table, $list, $placeholders, $key, $key),
            default => sprintf('INSERT INTO %s (%s) VALUES (%s) ON CONFLICT (%s) DO NOTHING', $table, $list, $placeholders, $key),
        };
    }

    /** @param list<string> $columns */
    public function insert(string $table, array $columns): string
    {
        $placeholders = implode(', ', array_map(static fn (string $column): string => ':' . $column, $columns));

        return sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', $columns), $placeholders);
    }

    /**
     * @param list<string> $columns
     * @param list<string> $keys
     * @param list<string> $updates
     */
    public function upsert(string $table, array $columns, array $keys, array $updates): string
    {
        $placeholders = implode(', ', array_map(static fn (string $column): string => ':' . $column, $columns));
        $list = implode(', ', $columns);
        if ($this->driver === 'mysql') {
            $set = implode(', ', array_map(static fn (string $column): string => $column . ' = VALUES(' . $column . ')', $updates));

            return sprintf('INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s', $table, $list, $placeholders, $set);
        }
        $set = implode(', ', array_map(static fn (string $column): string => $column . ' = excluded.' . $column, $updates));

        return sprintf('INSERT INTO %s (%s) VALUES (%s) ON CONFLICT (%s) DO UPDATE SET %s', $table, $list, $placeholders, implode(', ', $keys), $set);
    }

    /**
     * Runs $operation again when the database reports a deadlock, a serialization failure or a busy/locked
     * database. Those errors mean the statement was rolled back, so running it again cannot apply it twice.
     *
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    public static function retrying(\Closure $operation, int $attempts = 5): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $operation();
            } catch (StoreException $e) {
                if ($attempt >= $attempts || !self::isTransient($e)) {
                    throw $e;
                }
                usleep(random_int(5_000, 20_000) * $attempt);
            }
        }
    }

    public static function isTransient(StoreException $e): bool
    {
        $previous = $e->getPrevious();
        if (!$previous instanceof \PDOException) {
            return false;
        }
        $state = (string) $previous->getCode();
        $driverCode = is_array($previous->errorInfo) ? ($previous->errorInfo[1] ?? null) : null;

        return in_array($state, ['40001', '40P01'], true)
            || in_array($driverCode, [1205, 1213], true) // MySQL lock wait timeout, deadlock
            || ($state === 'HY000' && in_array($driverCode, [5, 6], true)); // SQLite busy, locked
    }

    public static function isMysqlDuplicateKey(StoreException $e): bool
    {
        $previous = $e->getPrevious();
        $driverCode = $previous instanceof \PDOException && is_array($previous->errorInfo) ? ($previous->errorInfo[1] ?? null) : null;

        return $previous instanceof \PDOException && (string) $previous->getCode() === '23000' && ($driverCode === 1062 || $driverCode === '1062');
    }

    /**
     * Runs a parameterized statement. Driver errors become StoreException without the SQL parameters in the message.
     *
     * @param array<string, string|int|null> $parameters
     */
    public static function run(PDO $pdo, string $sql, array $parameters = []): \PDOStatement
    {
        try {
            $statement = $pdo->prepare($sql);
            foreach ($parameters as $name => $value) {
                $statement->bindValue(':' . $name, $value, match (true) {
                    $value === null => PDO::PARAM_NULL,
                    is_int($value) => PDO::PARAM_INT,
                    default => PDO::PARAM_STR,
                });
            }
            $statement->execute();

            return $statement;
        } catch (\PDOException $e) {
            throw new StoreException('The notification store query failed (SQLSTATE ' . (string) $e->getCode() . ').', 0, $e);
        }
    }
}
