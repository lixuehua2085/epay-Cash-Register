<?php
declare(strict_types=1);
namespace Cashier;

final class Database
{
    public readonly \PDO $pdo;
    public readonly string $driver;

    public function __construct(array $config)
    {
        $this->pdo = new \PDO($config['dsn'], $config['user'] ?? null, $config['password'] ?? null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($this->driver === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
        }
    }

    public function transaction(callable $fn): mixed
    {
        if ($this->driver === 'sqlite') {
            $this->pdo->exec('BEGIN IMMEDIATE');
        } else {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $fn();
            if ($this->driver === 'sqlite') {
                $this->pdo->exec('COMMIT');
            } else {
                $this->pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            try {
                if ($this->driver === 'sqlite') {
                    $this->pdo->exec('ROLLBACK');
                } elseif ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } catch (\Throwable) {
                // Preserve the original exception.
            }
            throw $e;
        }
    }

    public function lockSuffix(): string
    {
        return $this->driver === 'mysql' ? ' FOR UPDATE' : '';
    }

    public static function uniqueViolation(\PDOException $e): bool
    {
        return $e->getCode() === '23000' && (
            (int)($e->errorInfo[1] ?? 0) === 1062 ||
            str_contains($e->getMessage(), 'UNIQUE constraint failed')
        );
    }

    public function migrate(): void
    {
        $file = dirname(__DIR__) . '/database/schema.' . $this->driver . '.sql';
        if (!is_file($file)) {
            throw new \RuntimeException('Unsupported database driver');
        }
        foreach (explode(';', file_get_contents($file)) as $sql) {
            if (trim($sql) !== '') {
                $this->pdo->exec($sql);
            }
        }
    }
}
