<?php

declare(strict_types=1);

namespace PlateGame;

use PDO;
use PDOException;
use InvalidArgumentException;

/** Provides a shared, lazily-created PDO connection. */
final class Database
{
    private ?PDO $connection = null;

    /** @param array{host:string, port?:int, name:string, user:string, password:string, charset?:string} $config */
    public function __construct(private readonly array $config)
    {
        foreach (['host', 'name', 'user', 'password'] as $key) {
            if (!array_key_exists($key, $config)) {
                throw new InvalidArgumentException("Missing database configuration value: {$key}");
            }
        }
    }

    public function getConnection(): PDO
    {
        if ($this->connection === null) {
            $host = $this->config['host'];
            $port = $this->config['port'] ?? 3306;
            $name = $this->config['name'];
            $charset = $this->config['charset'] ?? 'utf8mb4';
            $dsn = "mysql:host={$host};port={$port};dbname={$name};charset={$charset}";

            try {
                $this->connection = new PDO(
                    $dsn,
                    $this->config['user'],
                    $this->config['password'],
                    [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false,
                    ]
                );
            } catch (PDOException $exception) {
                throw new PDOException('Unable to connect to the configured database.', 0, $exception);
            }
        }

        return $this->connection;
    }
}
