<?php
declare(strict_types=1);

require __DIR__ . '/../config/bootstrap.php';
require __DIR__ . '/../services/SteamAPI.php';

$steamApi = new SteamAPI();

$mode = $_GET['openid_mode'] ?? null;

if (isset($_GET['logout'])) {
    // Logout changes session state, so it is a POST with a same-origin
    // check; a plain GET link could be triggered cross-site.
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_same_origin();

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
    json_response(['success' => true]);
}

if (isset($_GET['sync'])) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_same_origin();
    $steamId = require_auth();
    rate_limit('sync', 3, 300);

    $config = require __DIR__ . '/../config/config.php';
    if (getenv('DEMO_MODE') === '1' || $config['steam_api_key'] === '' || $config['steam_api_key'] === 'YOUR_STEAM_API_KEY_HERE') {
        json_response(['error' => 'Steam library sync is unavailable in demo mode or without a Steam API key.'], 503);
    }

    $db = DB::getConnection();
    $status = sync_user_from_steam($db, $steamApi, $steamId);
    if ($status !== 'ok') {
        json_response(['error' => 'Could not refresh your Steam library right now. Try again shortly.'], 502);
    }

    $countStmt = $db->prepare('SELECT COUNT(*) FROM user_games WHERE steam_id = ?');
    $countStmt->execute([$steamId]);
    json_response(['success' => true, 'library_count' => (int) $countStmt->fetchColumn()]);
}

// Demo login for local development, the seeded demo database and the test
// suite. It is dead code unless DEMO_MODE=1 is set explicitly; production
// deployments must never set it.
if (isset($_GET['demo_login'])) {
    if (getenv('DEMO_MODE') !== '1') {
        json_response(['error' => 'Not found'], 404);
    }

    rate_limit('login', 10, 60);

    $demoId = (string) $_GET['demo_login'];

    if (!preg_match('/^\d{17}$/', $demoId)) {
        json_response(['error' => 'Invalid demo user'], 422);
    }

    $db = DB::getConnection();
    $stmt = $db->prepare('SELECT steam_id FROM users WHERE steam_id = ?');
    $stmt->execute([$demoId]);

    if (!$stmt->fetch()) {
        json_response(['error' => 'Unknown demo user'], 404);
    }

    // Same session treatment as a real OpenID login.
    session_regenerate_id(true);
    $_SESSION['steam_id'] = $demoId;
    $_SESSION['authenticated_at'] = time();

    header('Location: /');
    exit;
}

if ($mode === 'cancel') {
    header('Location: /?auth=cancelled');
    exit;
}

if ($mode !== null) {
    // Assertion validation plus a full library sync is the most expensive
    // write path in the app.
    rate_limit('login', 10, 60);

    $steamId = $steamApi->validateLogin($_GET);

    if ($steamId === null) {
        header('Location: /?auth=failed');
        exit;
    }

    $db = DB::getConnection();
    $syncStatus = sync_user_from_steam($db, $steamApi, $steamId);

    if ($syncStatus === 'unavailable') {
        header('Location: /?auth=unavailable');
        exit;
    }

    if ($syncStatus !== 'ok') {
        header('Location: /?auth=failed');
        exit;
    }

    // Rotate the session ID so a pre-login session cannot be reused.
    session_regenerate_id(true);
    $_SESSION['steam_id'] = $steamId;
    $_SESSION['authenticated_at'] = time();

    header('Location: /');
    exit;
}

header('Location: ' . $steamApi->getLoginUrl());
exit;

/**
 * Fetch the player's Steam profile, ban status, and game library, and apply
 * them atomically. Preserves existing VAC ban status and game library if the
 * corresponding Steam endpoint fails transiently.
 *
 * @return 'ok'|'unavailable'|'error'
 */
function sync_user_from_steam(PDO $db, SteamAPI $steamApi, string $steamId): string
{
    $bundle = $steamApi->getProfileBundle($steamId);
    $summary = $bundle['summary'];

    if ($summary === null) {
        return 'unavailable';
    }

    $bans = $bundle['bans'];
    $ownedGames = $bundle['owned_games'];
    $recentGames = $bundle['recent_games'] ?? [];

    $name = (string) ($summary['personaname'] ?? 'Unknown');
    $avatar = (string) ($summary['avatarfull'] ?? '');

    $recentMap = [];
    foreach ($recentGames as $recent) {
        $recentMap[$recent['appid']] = $recent['playtime_2weeks'] ?? 0;
    }

    $db->beginTransaction();

    try {
        if ($bans !== null) {
            $isVacBanned = !empty($bans['VACBanned']) ? 1 : 0;
            $stmt = $db->prepare(
                'INSERT INTO users (steam_id, name, avatar, is_vac_banned)
                 VALUES (?, ?, ?, ?)
                 ON CONFLICT(steam_id) DO UPDATE SET
                     name = excluded.name,
                     avatar = excluded.avatar,
                     is_vac_banned = excluded.is_vac_banned,
                     last_updated = CURRENT_TIMESTAMP'
            );
            $stmt->execute([$steamId, $name, $avatar, $isVacBanned]);
        } else {
            // Preserve existing is_vac_banned when GetPlayerBans fails transiently.
            $stmt = $db->prepare(
                'INSERT INTO users (steam_id, name, avatar, is_vac_banned)
                 VALUES (?, ?, ?, 0)
                 ON CONFLICT(steam_id) DO UPDATE SET
                     name = excluded.name,
                     avatar = excluded.avatar,
                     last_updated = CURRENT_TIMESTAMP'
            );
            $stmt->execute([$steamId, $name, $avatar]);
        }

        if ($ownedGames !== null) {
            $del = $db->prepare('DELETE FROM user_games WHERE steam_id = ?');
            $del->execute([$steamId]);

            $rows = [];
            foreach ($ownedGames as $game) {
                $playtimeForever = (int) ($game['playtime_forever'] ?? 0);

                // Games never played add noise and storage without improving matches.
                if ($playtimeForever <= 0) {
                    continue;
                }

                $rows[] = [
                    $steamId,
                    (int) $game['appid'],
                    mb_substr((string) ($game['name'] ?? ''), 0, 200),
                    $playtimeForever,
                    (int) ($recentMap[$game['appid']] ?? 0),
                ];
            }

            // One multi-row statement per 150 games stays under SQLite's 999-variable limit.
            foreach (array_chunk($rows, 150) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?)'));
                $stmt = $db->prepare("INSERT OR REPLACE INTO user_games (steam_id, app_id, name, playtime_forever, playtime_2weeks) VALUES {$placeholders}");
                $stmt->execute(array_merge(...$chunk));
            }
        }

        $db->commit();
        return 'ok';
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Failed to sync Steam library: ' . $e->getMessage());
        return 'error';
    }
}
