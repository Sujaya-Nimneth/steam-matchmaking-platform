<?php
declare(strict_types=1);

require __DIR__ . '/../config/bootstrap.php';

require_auth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['error' => 'Method not allowed'], 405);
}

rate_limit('filters', 60, 60);
$db = DB::getConnection();

$stmt = $db->query("SELECT DISTINCT country FROM users WHERE setup_complete = 1 AND country IS NOT NULL AND country != '' ORDER BY country");
$countries = $stmt->fetchAll(PDO::FETCH_COLUMN);

$stmt = $db->query('
    SELECT DISTINCT ul.language
    FROM user_languages ul
    JOIN users u ON u.steam_id = ul.steam_id
    WHERE u.setup_complete = 1
    ORDER BY ul.language
');
$languages = $stmt->fetchAll(PDO::FETCH_COLUMN);

json_response([
    'countries' => $countries,
    'playstyles' => PLAYSTYLES,
    'languages' => $languages,
]);
