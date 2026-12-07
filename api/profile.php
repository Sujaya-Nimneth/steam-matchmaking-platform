<?php
declare(strict_types=1);

require __DIR__ . '/../config/bootstrap.php';

$steamId = require_auth();
$db = DB::getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $db->prepare('SELECT steam_id, name, avatar, discord_handle, playstyle, languages, age, country, setup_complete FROM users WHERE steam_id = ?');
    $stmt->execute([$steamId]);
    $user = $stmt->fetch();

    if (!$user) {
        json_response(['error' => 'Profile not found'], 404);
    }

    // languages is stored as a JSON array; deliver it decoded.
    $user['languages'] = json_decode((string) ($user['languages'] ?? '[]'), true) ?: [];

    $countStmt = $db->prepare('SELECT COUNT(*) FROM user_games WHERE steam_id = ?');
    $countStmt->execute([$steamId]);
    $user['library_count'] = (int) $countStmt->fetchColumn();

    json_response($user);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_same_origin();
    rate_limit('profile', 20, 60);

    $data = read_json_body();

    $discordRaw = $data['discord_handle'] ?? '';
    $playstyleRaw = $data['playstyle'] ?? '';
    $countryRaw = $data['country'] ?? '';
    $ageRaw = $data['age'] ?? null;
    $languagesRaw = $data['languages'] ?? [];

    if (!is_string($discordRaw)) {
        json_response(['success' => false, 'error' => 'Discord handle must be a string', 'field' => 'discord_handle'], 422);
    }
    if (!is_string($playstyleRaw)) {
        json_response(['success' => false, 'error' => 'Unknown playstyle', 'field' => 'playstyle'], 422);
    }
    if (!is_string($countryRaw)) {
        json_response(['success' => false, 'error' => 'Country must be a two letter code', 'field' => 'country'], 422);
    }

    $discord = trim($discordRaw);
    $playstyle = $playstyleRaw;
    $country = strtoupper(trim($countryRaw));

    $age = null;
    if ($ageRaw !== null && $ageRaw !== '') {
        if (is_int($ageRaw)) {
            $age = $ageRaw;
        } elseif (is_string($ageRaw) && preg_match('/^\d+$/', trim($ageRaw))) {
            $age = (int) trim($ageRaw);
        } else {
            json_response(['success' => false, 'error' => 'Age must be between 13 and 99', 'field' => 'age'], 422);
        }
    }

    if ($discord === '') {
        json_response(['success' => false, 'error' => 'Discord handle is required', 'field' => 'discord_handle'], 422);
    }

    if (mb_strlen($discord) > 64 || !preg_match('/^[A-Za-z0-9._#\-]+$/', $discord)) {
        json_response(['success' => false, 'error' => 'Discord handle contains invalid characters', 'field' => 'discord_handle'], 422);
    }

    if ($playstyle !== '' && !in_array($playstyle, PLAYSTYLES, true)) {
        json_response(['success' => false, 'error' => 'Unknown playstyle', 'field' => 'playstyle'], 422);
    }

    if ($country !== '' && !preg_match('/^[A-Z]{2}$/', $country)) {
        json_response(['success' => false, 'error' => 'Country must be a two letter code', 'field' => 'country'], 422);
    }

    if ($age !== null && ($age < 13 || $age > 99)) {
        json_response(['success' => false, 'error' => 'Age must be between 13 and 99', 'field' => 'age'], 422);
    }

    if (!is_array($languagesRaw)) {
        json_response(['success' => false, 'error' => 'Languages must be a list of strings', 'field' => 'languages'], 422);
    }

    $cleanedLanguages = [];
    foreach ($languagesRaw as $language) {
        if (!is_string($language)) {
            json_response(['success' => false, 'error' => 'Languages must be a list of strings', 'field' => 'languages'], 422);
        }
        $trimmed = trim($language);
        if ($trimmed !== '' && mb_strlen($trimmed) <= 32) {
            $cleanedLanguages[] = $trimmed;
        }
    }
    $languages = normalize_languages($cleanedLanguages);

    $db->beginTransaction();
    try {
        $stmt = $db->prepare('UPDATE users SET discord_handle = ?, playstyle = ?, languages = ?, age = ?, country = ?, setup_complete = 1, last_updated = CURRENT_TIMESTAMP WHERE steam_id = ?');
        $stmt->execute([
            $discord,
            $playstyle,
            json_encode($languages, JSON_UNESCAPED_UNICODE),
            $age,
            $country,
            $steamId,
        ]);

        $delLang = $db->prepare('DELETE FROM user_languages WHERE steam_id = ?');
        $delLang->execute([$steamId]);

        if ($languages !== []) {
            $insLang = $db->prepare('INSERT OR IGNORE INTO user_languages (steam_id, language) VALUES (?, ?)');
            foreach ($languages as $lang) {
                $insLang->execute([$steamId, $lang]);
            }
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    json_response(['success' => true]);
}

json_response(['error' => 'Method not allowed'], 405);
