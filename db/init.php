<?php
declare(strict_types=1);

// This script mutates the database and must only run from the command line.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../config/db.php';
require __DIR__ . '/../config/domain.php';

$db = DB::getConnection();
$schema = file_get_contents(__DIR__ . '/schema.sql');

if ($schema === false) {
    fwrite(STDERR, "Could not read db/schema.sql\n");
    exit(1);
}

try {
    $db->exec($schema);

    // Databases created before game names were stored need a forward migration.
    $columns = $db->query('PRAGMA table_info(user_games)')->fetchAll(PDO::FETCH_COLUMN, 1);

    if (!in_array('name', $columns, true)) {
        $db->exec('ALTER TABLE user_games ADD COLUMN name TEXT');
        echo "Migrated user_games: added name column\n";
    }

    // Backfill normalized user_languages from legacy JSON arrays.
    $rows = $db->query("
        SELECT u.steam_id, u.languages
        FROM users u
        WHERE u.languages IS NOT NULL
          AND u.languages NOT IN ('', '[]')
          AND NOT EXISTS (SELECT 1 FROM user_languages ul WHERE ul.steam_id = u.steam_id)
    ")->fetchAll();

    if ($rows !== []) {
        $insertLang = $db->prepare('INSERT OR IGNORE INTO user_languages (steam_id, language) VALUES (?, ?)');
        $db->beginTransaction();
        foreach ($rows as $row) {
            $decoded = json_decode((string) $row['languages'], true);
            if (!is_array($decoded)) {
                continue;
            }
            $strings = array_filter($decoded, 'is_string');
            foreach (normalize_languages($strings) as $lang) {
                $insertLang->execute([$row['steam_id'], $lang]);
            }
        }
        $db->commit();
        echo 'Migrated user_languages for ' . count($rows) . " players\n";
    }

    echo "Database initialized successfully.\n";
} catch (PDOException $e) {
    fwrite(STDERR, 'Error initializing database: ' . $e->getMessage() . "\n");
    exit(1);
}
