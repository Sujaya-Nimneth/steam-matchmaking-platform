<?php
declare(strict_types=1);

require __DIR__ . '/../config/bootstrap.php';
require __DIR__ . '/../services/MatchEngine.php';

$steamId = require_auth();
$db = DB::getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_same_origin();
    rate_limit('unmatch', 30, 60);

    $data = read_json_body();
    $action = $data['action'] ?? null;
    $targetId = $data['steam_id'] ?? null;

    if ($action !== 'unmatch' || !is_string($targetId) || !preg_match('/^\d{17}$/', $targetId) || $targetId === $steamId) {
        json_response(['error' => 'Invalid unmatch request'], 422);
    }

    [$user1, $user2] = canonical_pair($steamId, $targetId);
    $db->beginTransaction();
    try {
        $del = $db->prepare('DELETE FROM matches WHERE user1_id = ? AND user2_id = ?');
        $del->execute([$user1, $user2]);

        $pass = $db->prepare(
            "INSERT INTO swipes (swiper_id, swiped_id, action) VALUES (?, ?, 'pass')
             ON CONFLICT(swiper_id, swiped_id) DO UPDATE SET action = 'pass', created_at = CURRENT_TIMESTAMP"
        );
        $pass->execute([$steamId, $targetId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    json_response(['success' => true]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['error' => 'Method not allowed'], 405);
}

if (isset($_GET['list'])) {
    rate_limit('matches_list', 60, 60);
    $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    json_response(list_matches($db, $steamId, $limit, $offset));
}

// The discovery join is the most expensive read in the app.
rate_limit('deck', 30, 60);

$stmt = $db->prepare('SELECT * FROM users WHERE steam_id = ?');
$stmt->execute([$steamId]);
$currentUser = $stmt->fetch();

if (!$currentUser) {
    json_response(['error' => 'Profile not found'], 404);
}

$stmt = $db->prepare('SELECT app_id, name, playtime_forever, playtime_2weeks FROM user_games WHERE steam_id = ?');
$stmt->execute([$steamId]);
$currentGames = $stmt->fetchAll();
$currentLibrarySize = count($currentGames);
$currentGamesByApp = [];
foreach ($currentGames as $game) {
    $currentGamesByApp[(int) $game['app_id']] = $game;
}

$filters = [];
$filterSql = '';

if (($_GET['no_vac'] ?? '') === '1') {
    $filterSql .= ' AND u.is_vac_banned = 0 ';
}

$country = strtoupper(trim((string) ($_GET['country'] ?? '')));
if ($country !== '' && preg_match('/^[A-Z]{2}$/', $country)) {
    $filterSql .= ' AND u.country = ? ';
    $filters[] = $country;
}

$playstyle = (string) ($_GET['playstyle'] ?? '');
if ($playstyle !== '' && in_array($playstyle, PLAYSTYLES, true)) {
    $filterSql .= ' AND u.playstyle = ? ';
    $filters[] = $playstyle;
}

$language = trim((string) ($_GET['language'] ?? ''));
if ($language !== '' && mb_strlen($language, 'UTF-8') <= 32) {
    $filterSql .= ' AND EXISTS (SELECT 1 FROM user_languages ul WHERE ul.steam_id = u.steam_id AND ul.language = ?) ';
    $filters[] = mb_convert_case($language, MB_CASE_TITLE, 'UTF-8');
}

// Phase 1: rank every candidate that shares at least one game by overlap
// depth and keep the top 300. The user_games self-join is the expensive part
// of discovery, so the shared-row hydration below is bounded to a fixed set
// of candidates instead of the entire user base. Positional parameters only
// — PDO cannot mix named and positional placeholders.
$candidateSql = "
    SELECT u.steam_id
    FROM users u
    JOIN user_games g ON g.steam_id = u.steam_id
    JOIN user_games mine ON mine.app_id = g.app_id AND mine.steam_id = ?
    WHERE u.steam_id != ?
      AND u.setup_complete = 1
      AND NOT EXISTS (
          SELECT 1 FROM swipes s WHERE s.swiper_id = ? AND s.swiped_id = u.steam_id
      )
      {$filterSql}
    GROUP BY u.steam_id
    ORDER BY COUNT(*) DESC
    LIMIT 300
";

$stmt = $db->prepare($candidateSql);
$stmt->execute(array_merge([$steamId, $steamId, $steamId], $filters));
$candidateIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

$candidates = [];
$sharedByCandidate = [];
$sharedMineByCandidate = [];

if ($candidateIds !== []) {
    // Phase 2: one query returns the bounded candidates together with all
    // of their shared rows, instead of one query per candidate. Positional
    // parameters only — PDO cannot mix named and positional placeholders.
    $placeholders = implode(',', array_fill(0, count($candidateIds), '?'));
    $mePos = array_merge([$steamId], $candidateIds);

    $sql = "
        SELECT u.steam_id, u.name, u.avatar, u.playstyle, u.languages, u.country, u.age,
               g.app_id, g.name AS game_name, g.playtime_forever, g.playtime_2weeks
        FROM users u
        JOIN user_games g ON g.steam_id = u.steam_id
        JOIN user_games mine ON mine.app_id = g.app_id AND mine.steam_id = ?
        WHERE u.steam_id IN ({$placeholders})
        ORDER BY u.steam_id
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute($mePos);

    while ($row = $stmt->fetch()) {
        $candidateId = $row['steam_id'];

        if (!isset($candidates[$candidateId])) {
            $languages = json_decode((string) ($row['languages'] ?? '[]'), true) ?: [];

            $candidates[$candidateId] = [
                'steam_id' => $row['steam_id'],
                'name' => $row['name'],
                'avatar' => $row['avatar'],
                'playstyle' => $row['playstyle'],
                'languages' => $languages,
                'country' => $row['country'],
                'age' => $row['age'] !== null ? (int) $row['age'] : null,
            ];
        }

        $appId = (int) $row['app_id'];

        $sharedByCandidate[$candidateId][] = [
            'app_id' => $appId,
            'name' => $row['game_name'],
            'playtime_forever' => (int) $row['playtime_forever'],
            'playtime_2weeks' => (int) $row['playtime_2weeks'],
        ];

        if (isset($currentGamesByApp[$appId])) {
            $sharedMineByCandidate[$candidateId][] = $currentGamesByApp[$appId];
        }
    }
}

$librarySizes = candidate_library_sizes($db, array_keys($candidates));

$matches = [];

foreach ($candidates as $candidateId => $candidate) {
    $matchData = MatchEngine::calculateScore(
        $currentUser,
        $candidate,
        $sharedMineByCandidate[$candidateId] ?? [],
        $sharedByCandidate[$candidateId],
        $currentLibrarySize,
        $librarySizes[$candidateId] ?? 0
    );

    if ($matchData['score'] <= 0) {
        continue;
    }

    // Discord handles stay hidden until both players like each other.
    $matches[] = [
        'steam_id' => $candidate['steam_id'],
        'name' => $candidate['name'],
        'avatar' => $candidate['avatar'],
        'playstyle' => $candidate['playstyle'],
        'languages' => $candidate['languages'],
        'country' => $candidate['country'],
        'age' => $candidate['age'],
        'score' => $matchData['score'],
        'shared_count' => $matchData['shared_count'],
        'recent_shared_count' => $matchData['recent_shared_count'],
        'breakdown' => $matchData['breakdown'],
        'shared_games' => $matchData['shared_games'],
    ];
}

usort($matches, static function (array $a, array $b) {
    return [$b['score'], $b['shared_count']] <=> [$a['score'], $a['shared_count']];
});

json_response(['matches' => array_slice($matches, 0, 20)]);

/**
 * Total owned games per candidate, used to weight library overlap.
 *
 * @param string[] $steamIds
 * @return array<string, int>
 */
function candidate_library_sizes(PDO $db, array $steamIds): array
{
    if ($steamIds === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($steamIds), '?'));
    $stmt = $db->prepare("SELECT steam_id, COUNT(*) AS total FROM user_games WHERE steam_id IN ({$placeholders}) GROUP BY steam_id");
    $stmt->execute($steamIds);

    $sizes = [];
    foreach ($stmt->fetchAll() as $row) {
        $sizes[$row['steam_id']] = (int) $row['total'];
    }

    return $sizes;
}

/**
 * Confirmed matches for the current player, including the Discord handle that
 * is only revealed once both sides liked each other.
 */
function list_matches(PDO $db, string $steamId, int $limit = 50, int $offset = 0): array
{
    $countStmt = $db->prepare('SELECT COUNT(*) FROM matches WHERE user1_id = :me OR user2_id = :me');
    $countStmt->execute([':me' => $steamId]);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT m.created_at,
               u.steam_id, u.name, u.avatar, u.playstyle, u.country, u.languages, u.discord_handle
        FROM matches m
        JOIN users u
          ON u.steam_id = CASE WHEN m.user1_id = :me THEN m.user2_id ELSE m.user1_id END
        WHERE m.user1_id = :me OR m.user2_id = :me
        ORDER BY m.created_at DESC
        LIMIT :limit OFFSET :offset
    ");
    $stmt->bindValue(':me', $steamId, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $matches = [];

    foreach ($stmt->fetchAll() as $row) {
        $matches[] = [
            'steam_id' => $row['steam_id'],
            'name' => $row['name'],
            'avatar' => $row['avatar'],
            'playstyle' => $row['playstyle'],
            'country' => $row['country'],
            'languages' => json_decode((string) ($row['languages'] ?? '[]'), true) ?: [],
            'discord_handle' => $row['discord_handle'],
            'matched_at' => $row['created_at'],
            'steam_profile_url' => 'https://steamcommunity.com/profiles/' . $row['steam_id'],
        ];
    }

    return [
        'matches' => $matches,
        'total' => $total,
        'has_more' => ($offset + count($matches)) < $total,
    ];
}
