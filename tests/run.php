<?php
declare(strict_types=1);

/**
 * Dependency-free regression tests. Run with: php tests/run.php
 */

$root = dirname(__DIR__);

// Isolate the suite in a throwaway database; it must never touch a
// developer's real database.sqlite.
$testDb = sys_get_temp_dir() . '/lfg-tests-' . getmypid() . '.sqlite';
putenv('DB_PATH=' . $testDb);
register_shutdown_function(static function () use ($testDb): void {
    foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
        @unlink($testDb . $suffix);
    }
});

require $root . '/config/db.php';
require $root . '/config/domain.php';
require $root . '/services/SteamAPI.php';
require $root . '/services/MatchEngine.php';

DB::getConnection()->exec((string) file_get_contents($root . '/db/schema.sql'));

$failures = 0;
$passed = 0;

function test(string $name, callable $fn): void
{
    global $failures, $passed;

    try {
        $fn();
        $passed++;
        echo "  ok   {$name}\n";
    } catch (Throwable $e) {
        $failures++;
        echo "  FAIL {$name}: {$e->getMessage()}\n";
    }
}

function assert_true(bool $condition, string $message = 'expected true'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assert_same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($message !== '' ? $message . ': ' : '')
            . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

echo "SteamAPI::validateLogin\n";

$api = new SteamAPI(static fn (string $url, string $body): string => "ns:http://specs.openid.net/auth/2.0\nis_valid:true\n");

$validAssertion = static function () use ($api): array {
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $steamId = 'https://steamcommunity.com/openid/id/76561198000000001';
    return [
        'openid_mode' => 'id_res',
        'openid_op_endpoint' => 'https://steamcommunity.com/openid/login',
        'openid_claimed_id' => $steamId,
        'openid_identity' => $steamId,
        'openid_return_to' => 'http://localhost:8000/api/auth.php',
        'openid_response_nonce' => $now . 'unique' . bin2hex(random_bytes(4)),
        'openid_assoc_handle' => 'handle-123',
        'openid_signed' => 'signed,op_endpoint,claimed_id,identity,return_to,response_nonce,assoc_handle',
        'openid_sig' => 'sig-xyz',
    ];
};

test('rejects a non-id_res assertion', function () use ($api) {
    assert_same(null, $api->validateLogin(['openid_mode' => 'cancel']));
});

test('rejects a missing mode', function () use ($api) {
    assert_same(null, $api->validateLogin([]));
});

test('rejects an assertion without claimed_id', function () use ($api, $validAssertion) {
    $p = $validAssertion();
    unset($p['openid_claimed_id']);
    assert_same(null, $api->validateLogin($p));
});

test('rejects an assertion where claimed_id is not signed', function () use ($api, $validAssertion) {
    $p = $validAssertion();
    $p['openid_signed'] = 'signed,op_endpoint,identity,return_to,response_nonce,assoc_handle';
    assert_same(null, $api->validateLogin($p));
});

test('rejects empty string fields', function () use ($api, $validAssertion) {
    $p = $validAssertion();
    $p['openid_assoc_handle'] = '';
    assert_same(null, $api->validateLogin($p));
});

test('rejects wrong op_endpoint', function () use ($api, $validAssertion) {
    $p = $validAssertion();
    $p['openid_op_endpoint'] = 'https://evil.example/openid';
    assert_same(null, $api->validateLogin($p));
});

test('rejects forged return_to from another site', function () use ($api, $validAssertion) {
    $p = $validAssertion();
    $p['openid_return_to'] = 'https://other-site.example/callback';
    assert_same(null, $api->validateLogin($p));
});

test('rejects mismatched identity and claimed_id', function () use ($api, $validAssertion) {
    $p = $validAssertion();
    $p['openid_identity'] = 'https://steamcommunity.com/openid/id/76561198000000002';
    assert_same(null, $api->validateLogin($p));
});

test('rejects stale response_nonce', function () use ($api, $validAssertion) {
    $p = $validAssertion();
    $p['openid_response_nonce'] = gmdate('Y-m-d\TH:i:s\Z', time() - 600) . 'old';
    assert_same(null, $api->validateLogin($p));
});

test('accepts a valid signed assertion and rejects its replay', function () use ($api, $validAssertion) {
    $p = $validAssertion();
    assert_same('76561198000000001', $api->validateLogin($p));
    assert_same(null, $api->validateLogin($p), 'replayed nonce must be rejected');
});

echo "\nDB\n";

test('enables foreign keys on every connection', function () use ($root) {
    $db = DB::getConnection();
    assert_same(1, (int) $db->query('PRAGMA foreign_keys')->fetchColumn());
});

test('enables WAL journaling', function () use ($root) {
    $db = DB::getConnection();
    assert_same('wal', strtolower((string) $db->query('PRAGMA journal_mode')->fetchColumn()));
});

echo "\nMatchEngine\n";

$gamesA = [
    ['app_id' => 570, 'playtime_forever' => 6000, 'playtime_2weeks' => 120],
    ['app_id' => 730, 'playtime_forever' => 3000, 'playtime_2weeks' => 0],
];

test('returns zero when there are no shared games', function () use ($gamesA) {
    $result = MatchEngine::calculateScore(['playstyle' => 'Chill'], ['playstyle' => 'Chill'], $gamesA, [
        ['app_id' => 10, 'playtime_forever' => 100, 'playtime_2weeks' => 0],
    ]);
    assert_same(0, $result['score']);
    assert_same([], $result['shared_games']);
});

test('scores similar playtime higher than mismatched playtime', function () use ($gamesA) {
    $close = MatchEngine::calculateScore([], [], $gamesA, [
        ['app_id' => 570, 'playtime_forever' => 5800, 'playtime_2weeks' => 60],
        ['app_id' => 730, 'playtime_forever' => 2900, 'playtime_2weeks' => 0],
    ]);
    $far = MatchEngine::calculateScore([], [], $gamesA, [
        ['app_id' => 570, 'playtime_forever' => 60, 'playtime_2weeks' => 0],
        ['app_id' => 730, 'playtime_forever' => 30, 'playtime_2weeks' => 0],
    ]);
    assert_true($close['score'] > $far['score'], 'close playtime should score higher');
});

test('never exceeds 100', function () use ($gamesA) {
    $many = [];
    for ($i = 1; $i <= 60; $i++) {
        $many[] = ['app_id' => $i, 'playtime_forever' => 6000, 'playtime_2weeks' => 100];
    }
    $result = MatchEngine::calculateScore(['playstyle' => 'Chill'], ['playstyle' => 'Chill'], $many, $many);
    assert_true($result['score'] <= 100, 'score must be capped at 100');
});

test('limits shared game details to three', function () {
    $five = [];
    for ($i = 1; $i <= 5; $i++) {
        $five[] = ['app_id' => $i, 'name' => "Game {$i}", 'playtime_forever' => 600 * $i, 'playtime_2weeks' => 0];
    }
    $result = MatchEngine::calculateScore([], [], $five, $five);
    assert_same(3, count($result['shared_games']));
    assert_same(5, $result['shared_count']);
});

test('marks recent false when only one player played recently', function () {
    $a = [['app_id' => 570, 'name' => 'Dota 2', 'playtime_forever' => 600, 'playtime_2weeks' => 120]];
    $b = [['app_id' => 570, 'name' => 'Dota 2', 'playtime_forever' => 600, 'playtime_2weeks' => 0]];
    $result = MatchEngine::calculateScore([], [], $a, $b);
    assert_same(false, $result['shared_games'][0]['recent']);
    assert_same(0, $result['recent_shared_count']);
    assert_same(0, $result['breakdown']['recency']);
});

test('includes breakdown sub-scores in calculation output', function () {
    $a = [['app_id' => 570, 'name' => 'Dota 2', 'playtime_forever' => 600, 'playtime_2weeks' => 120]];
    $result = MatchEngine::calculateScore(['playstyle' => 'Chill'], ['playstyle' => 'Chill'], $a, $a, 1, 1);
    assert_same(100, $result['breakdown']['coverage']);
    assert_same(100, $result['breakdown']['playtime']);
    assert_same(100, $result['breakdown']['recency']);
    assert_same(5, $result['breakdown']['playstyle_bonus']);
    assert_same(1, $result['recent_shared_count']);
});

test('reports how many games were shared', function () use ($gamesA) {
    $result = MatchEngine::calculateScore([], [], $gamesA, [
        ['app_id' => 570, 'playtime_forever' => 100, 'playtime_2weeks' => 0],
        ['app_id' => 730, 'playtime_forever' => 100, 'playtime_2weeks' => 0],
        ['app_id' => 440, 'playtime_forever' => 100, 'playtime_2weeks' => 0],
    ]);
    assert_same(2, $result['shared_count']);
});

test('preserves the shared game name for the UI', function () use ($gamesA) {
    $result = MatchEngine::calculateScore([], [], $gamesA, [
        ['app_id' => 570, 'name' => 'Dota 2', 'playtime_forever' => 6000, 'playtime_2weeks' => 100],
    ]);
    assert_same('Dota 2', $result['shared_games'][0]['name']);
});

test('rewards library coverage over a larger unrelated library', function () {
    // Two players with the same three games versus one shared game out of 100.
    $smallA = [
        ['app_id' => 1, 'playtime_forever' => 600, 'playtime_2weeks' => 0],
        ['app_id' => 2, 'playtime_forever' => 600, 'playtime_2weeks' => 0],
        ['app_id' => 3, 'playtime_forever' => 600, 'playtime_2weeks' => 0],
    ];
    $broadA = [
        ['app_id' => 1, 'playtime_forever' => 600, 'playtime_2weeks' => 0],
    ];

    $tight = MatchEngine::calculateScore([], [], $smallA, $smallA, 3, 3);
    $loose = MatchEngine::calculateScore([], [], $broadA, $broadA, 100, 100);

    assert_true($tight['score'] > $loose['score'], 'a full library match should outrank one shared game');
});

test('does not award 100 for a handful of recent shared games', function () {
    $games = [];
    for ($i = 1; $i <= 7; $i++) {
        $games[] = ['app_id' => $i, 'playtime_forever' => 600, 'playtime_2weeks' => 120];
    }
    $result = MatchEngine::calculateScore([], [], $games, $games, 7, 7);
    assert_true($result['score'] < 100, 'seven perfect games should not be a perfect score');
    assert_true($result['score'] >= 90, 'seven perfect games should still score very high');
});

test('adds a small bonus for a matching playstyle', function () use ($gamesA) {
    $without = MatchEngine::calculateScore(['playstyle' => 'Chill'], ['playstyle' => 'Competitive'], $gamesA, $gamesA);
    $with = MatchEngine::calculateScore(['playstyle' => 'Chill'], ['playstyle' => 'Chill'], $gamesA, $gamesA);
    assert_true($with['score'] > $without['score'], 'matching playstyle should score higher');
});

test('breaks ties deterministically on identical input', function () use ($gamesA) {
    $first = MatchEngine::calculateScore([], [], $gamesA, $gamesA);
    $second = MatchEngine::calculateScore([], [], $gamesA, $gamesA);
    assert_same($first, $second);
});

// HTTP integration suite: boots the built-in server and exercises the API.
require __DIR__ . '/integration.php';

echo "\n{$passed} passed, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
