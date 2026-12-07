<?php
declare(strict_types=1);

class SteamAPI
{
    private const API_HOST = 'https://api.steampowered.com';
    private const OPENID_ENDPOINT = 'https://steamcommunity.com/openid/login';
    private const TIMEOUT_SECONDS = 10;

    private string $apiKey;
    private string $baseUrl;
    /** @var ?callable */
    private $httpPost;
    private ?PDO $db;

    public function __construct(?callable $httpPost = null, ?PDO $db = null)
    {
        $config = require __DIR__ . '/../config/config.php';
        $this->apiKey = (string) $config['steam_api_key'];
        $this->baseUrl = (string) $config['base_url'];
        $this->httpPost = $httpPost;
        $this->db = $db;
    }

    public function getLoginUrl(): string
    {
        $params = [
            'openid.ns'         => 'http://specs.openid.net/auth/2.0',
            'openid.mode'       => 'checkid_setup',
            'openid.return_to'  => $this->baseUrl . '/api/auth.php',
            'openid.realm'      => $this->baseUrl,
            'openid.identity'   => 'http://specs.openid.net/auth/2.0/identifier_select',
            'openid.claimed_id' => 'http://specs.openid.net/auth/2.0/identifier_select',
        ];

        return self::OPENID_ENDPOINT . '?' . http_build_query($params);
    }

    /**
     * Verify a Steam OpenID assertion and return the 64-bit Steam ID.
     *
     * Returns null when the response is not a successful assertion, when
     * required OpenID 2.0 fields are missing/unsigned/mismatched, when the
     * nonce is stale or replayed, or when Steam rejects it.
     */
    public function validateLogin(array $params): ?string
    {
        if (($params['openid_mode'] ?? '') !== 'id_res') {
            return null;
        }

        $required = [
            'openid_op_endpoint',
            'openid_claimed_id',
            'openid_identity',
            'openid_return_to',
            'openid_response_nonce',
            'openid_assoc_handle',
            'openid_signed',
            'openid_sig',
        ];
        foreach ($required as $key) {
            if (!isset($params[$key]) || !is_string($params[$key]) || $params[$key] === '') {
                return null;
            }
        }

        if ($params['openid_op_endpoint'] !== self::OPENID_ENDPOINT) {
            return null;
        }

        if ($params['openid_return_to'] !== $this->baseUrl . '/api/auth.php') {
            return null;
        }

        if ($params['openid_identity'] !== $params['openid_claimed_id']) {
            return null;
        }

        if (!preg_match('#^https://steamcommunity\.com/openid/id/(\d{17})$#', $params['openid_claimed_id'], $matches)) {
            return null;
        }

        $nonce = $params['openid_response_nonce'];
        if (strlen($nonce) > 255 || !preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z)/', $nonce, $nonceMatch)) {
            return null;
        }

        $nonceTime = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $nonceMatch[1], new DateTimeZone('UTC'));
        if ($nonceTime === false || abs(time() - $nonceTime->getTimestamp()) > 300) {
            return null;
        }

        // Without this check an attacker can supply any claimed_id or return_to
        // while Steam only signs the fields it was asked to sign.
        $signedFields = array_map('trim', explode(',', $params['openid_signed']));
        $mustSign = ['op_endpoint', 'claimed_id', 'identity', 'return_to', 'response_nonce', 'assoc_handle'];
        foreach ($mustSign as $field) {
            if (!in_array($field, $signedFields, true)) {
                return null;
            }
        }

        $validateParams = [
            'openid.ns'           => 'http://specs.openid.net/auth/2.0',
            'openid.mode'         => 'check_authentication',
            'openid.assoc_handle' => $params['openid_assoc_handle'],
            'openid.signed'       => $params['openid_signed'],
            'openid.sig'          => $params['openid_sig'],
        ];

        foreach ($signedFields as $field) {
            if ($field === 'mode') {
                continue;
            }
            $key = 'openid_' . str_replace('.', '_', $field);
            if (isset($params[$key]) && is_string($params[$key])) {
                $validateParams['openid.' . $field] = $params[$key];
            }
        }

        $body = http_build_query($validateParams);
        $result = $this->httpPost !== null
            ? ($this->httpPost)(self::OPENID_ENDPOINT, $body)
            : $this->post(self::OPENID_ENDPOINT, $body);

        if (!is_string($result) || !preg_match('/^is_valid\s*:\s*true/im', $result)) {
            return null;
        }

        if (!$this->consumeNonce($nonce, $nonceTime->getTimestamp() + 300)) {
            return null;
        }

        return $matches[1];
    }

    private function consumeNonce(string $nonce, int $expiresAt): bool
    {
        $db = $this->db ?? DB::getConnection();
        $now = time();

        $prune = $db->prepare('DELETE FROM openid_nonces WHERE expires_at < ?');
        $prune->execute([$now]);

        $insert = $db->prepare('INSERT OR IGNORE INTO openid_nonces (nonce, expires_at) VALUES (?, ?)');
        $insert->execute([$nonce, $expiresAt]);

        return $insert->rowCount() === 1;
    }

    private function post(string $url, string $body): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $result = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        if ($result === false || $status !== 200) {
            error_log(sprintf('Steam OpenID validation failed: status=%d error=%s', $status, $error));
            return null;
        }

        return (string) $result;
    }

    /**
     * Run several Web API GET calls concurrently. Steam serves the profile
     * endpoints independently, so login latency drops from the sum of the
     * calls to the slowest single one.
     *
     * @param array<string, array{0: string, 1: array}> $calls name => [endpoint, params]
     * @return array<string, ?array> decoded responses, null on failure
     */
    private function makeApiCalls(array $calls): array
    {
        if ($this->apiKey === '' || $this->apiKey === 'YOUR_STEAM_API_KEY_HERE') {
            error_log('STEAM_API_KEY is not configured; refusing to call the Steam Web API.');
            return array_fill_keys(array_keys($calls), null);
        }

        $multi = curl_multi_init();
        $handles = [];

        foreach ($calls as $name => [$endpoint, $params]) {
            $params['key'] = $this->apiKey;

            $ch = curl_init(self::API_HOST . $endpoint . '?' . http_build_query($params));
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);

            curl_multi_add_handle($multi, $ch);
            $handles[$name] = [$ch, $endpoint];
        }

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 0.2);
            }
        } while ($running > 0 && $status === CURLM_OK);

        $results = [];

        foreach ($handles as $name => [$ch, $endpoint]) {
            $response = curl_multi_getcontent($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);

            // curl_close()/curl_multi_close() are no-ops since PHP 8.0 and
            // deprecated in newer PHP; handles are released on destruction.

            if ($response === false || $response === null || $httpCode !== 200) {
                error_log(sprintf('Steam API call failed: %s status=%d error=%s', $endpoint, $httpCode, $error));
                $results[$name] = null;
                continue;
            }

            $decoded = json_decode($response, true);
            $results[$name] = is_array($decoded) ? $decoded : null;
        }

        return $results;
    }

    /**
     * Profile summary, ban status, owned games and recent games in a single
     * concurrent round trip. Failed calls come back as null / empty arrays.
     */
    public function getProfileBundle(string $steamId): array
    {
        $results = $this->makeApiCalls([
            'summary' => ['/ISteamUser/GetPlayerSummaries/v0002/', ['steamids' => $steamId]],
            'bans' => ['/ISteamUser/GetPlayerBans/v1/', ['steamids' => $steamId]],
            'owned' => ['/IPlayerService/GetOwnedGames/v0001/', [
                'steamid' => $steamId,
                'include_appinfo' => 1,
                'include_played_free_games' => 1,
                'format' => 'json',
            ]],
            'recent' => ['/IPlayerService/GetRecentlyPlayedGames/v0001/', [
                'steamid' => $steamId,
                'format' => 'json',
            ]],
        ]);

        return [
            'summary' => $results['summary']['response']['players'][0] ?? null,
            'bans' => $results['bans']['players'][0] ?? null,
            'owned_games' => is_array($results['owned']) ? ($results['owned']['response']['games'] ?? []) : null,
            'recent_games' => is_array($results['recent']) ? ($results['recent']['response']['games'] ?? []) : null,
        ];
    }
}
