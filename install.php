<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this installer from the command line.\n");
}

$config = require __DIR__ . '/autoload.php';
$database = new PlateGame\Database($config['database']);
$connection = $database->getConnection();

$sqlFiles = array_map(
    static fn (string $filename): string => __DIR__ . '/sql/' . $filename,
    [
        'state_capitals.sql',
        'state_adjacents.sql',
        'bonus_points.sql',
        'games.sql',
        'players.sql',
        'plate_entries.sql',
    ]
);

foreach ($sqlFiles as $sqlFile) {
    // SQL filenames match the table they create, such as state_capitals.sql.
    $tableName = pathinfo($sqlFile, PATHINFO_FILENAME);
    if (!is_file($sqlFile)) {
        fwrite(STDERR, "SQL file not found: {$sqlFile}.\n");
        exit(1);
    }
    $tableCheck = $connection->prepare(
        'SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :table_name'
    );
    $tableCheck->execute(['table_name' => $tableName]);

    if ((int) $tableCheck->fetchColumn() > 0) {
        echo "Skipping {$tableName}: table already exists.\n";
        continue;
    }

    $source = file_get_contents($sqlFile);
    if ($source === false) {
        fwrite(STDERR, "Could not read {$sqlFile}.\n");
        exit(1);
    }

    // Remove full-line SQL comments before splitting the file into statements.
    $source = preg_replace('/^\s*--.*$/m', '', $source);
    if ($source === null) {
        fwrite(STDERR, "Could not parse {$sqlFile}.\n");
        exit(1);
    }

    try {
        foreach (explode(';', $source) as $statement) {
            if (trim($statement) !== '') {
                $connection->exec($statement);
            }
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, "Failed while installing {$tableName}: {$exception->getMessage()}\n");
        exit(1);
    }

    echo "Installed {$tableName}.\n";
}

echo "Database installation complete.\n";
