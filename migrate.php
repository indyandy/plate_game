<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run migrations from the command line.\n");
}

$config = require __DIR__ . '/autoload.php';
$database = new PlateGame\Database($config['database']);
$connection = $database->getConnection();

$connection->exec(
    'CREATE TABLE IF NOT EXISTS schema_migrations (
        migration_key VARCHAR(100) NOT NULL PRIMARY KEY,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);

$migrationKey = '001_player_pin_fields';
$migrationCheck = $connection->prepare(
    'SELECT migration_key FROM schema_migrations WHERE migration_key = :migration_key'
);
$migrationCheck->execute(['migration_key' => $migrationKey]);
if ($migrationCheck->fetchColumn() !== false) {
    echo "Migration {$migrationKey} already applied.\n";
    exit(0);
}

$playerTableCheck = $connection->prepare(
    'SELECT COUNT(*) FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_name = :table_name'
);
$playerTableCheck->execute(['table_name' => 'players']);
if ((int) $playerTableCheck->fetchColumn() === 0) {
    fwrite(STDERR, "The players table does not exist. Run php install.php first.\n");
    exit(1);
}

$columns = [
    'pin_hash' => 'VARCHAR(255) NULL DEFAULT NULL',
    'pin_failed_attempts' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
    'pin_locked_until' => 'DATETIME NULL DEFAULT NULL',
];
$columnCheck = $connection->prepare(
    'SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = :table_name AND column_name = :column_name'
);

try {
    foreach ($columns as $columnName => $definition) {
        $columnCheck->execute(['table_name' => 'players', 'column_name' => $columnName]);
        if ((int) $columnCheck->fetchColumn() === 0) {
            $connection->exec("ALTER TABLE players ADD COLUMN `{$columnName}` {$definition}");
            echo "Added players.{$columnName}.\n";
        } else {
            echo "Found players.{$columnName}.\n";
        }
    }

    $recordMigration = $connection->prepare(
        'INSERT INTO schema_migrations (migration_key) VALUES (:migration_key)'
    );
    $recordMigration->execute(['migration_key' => $migrationKey]);
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration failed: {$exception->getMessage()}\n");
    exit(1);
}

echo "Migration {$migrationKey} applied.\n";
