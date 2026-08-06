<?php

namespace App\Services;

use App\Models\UserConnection;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class TidalService
{
    private const BASE_URL = 'https://openapi.tidal.com/v2';
    private const AUTH_URL = 'https://login.tidal.com';

    private string $clientId;
    private string $clientSecret;
    private string $redirectUri;
    private string $countryCode;
    private Client $http;
    private TidalThrottler $throttler;

    public function __construct(array $config, TidalThrottler $throttler)
    {
        $this->clientId = $config['client_id'] ?? '';
        $this->clientSecret = $config['client_secret'] ?? '';
        $this->redirectUri = $config['redirect_uri'] ?? '';
        $this->countryCode = $config['country_code'] ?? 'US';
        $this->throttler = $throttler;

        $this->http = new Client([
            'headers' => [
                'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) '
                    .'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                'Accept' => 'application/json, text/plain, */*',
                'Origin' => 'https://login.tidal.com',
            ],
        ]);
    }

    public static function generateCodeVerifier(): string
    {
        return self::base64UrlEncode(random_bytes(64));
    }

    public static function generateCodeChallenge(string $verifier): string
    {
        return self::base64UrlEncode(hash('sha256', $verifier, true));
    }

    public function getAuthorizationUrl(string $state): array
    {
        $verifier = self::generateCodeVerifier();
        $challenge = self::generateCodeChallenge($verifier);

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'scope' => 'playlists.read playlists.write user.read',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => $state,
        ]);

        return [self::AUTH_URL.'/oauth2/authorize?'.$query, $verifier];
    }

    public function handleCallback(string $code, string $userId, string $codeVerifier): UserConnection
    {
        $token = $this->postForm('/oauth2/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
            'client_id' => $this->clientId,
            'code_verifier' => $codeVerifier,
        ]);

        $profile = $this->getJsonApi($token['access_token'], '/users/me');

        $conn = UserConnection::where('user_id', $userId)->where('service', 'tidal')->first()
            ?? new UserConnection(['user_id' => $userId, 'service' => 'tidal']);

        $conn->access_token = $token['access_token'];
        $conn->refresh_token = $token['refresh_token'] ?? '';
        $conn->expires_at = now()->addSeconds($token['expires_in']);
        $conn->service_user_id = $profile['data']['id'] ?? '';
        $conn->display_name = $profile['data']['attributes']['username'] ?? '';
        $conn->save();

        return $conn;
    }

    private function accessToken(string $userId): string
    {
        $conn = UserConnection::where('user_id', $userId)->where('service', 'tidal')->first();
        if ($conn === null) {
            throw new RuntimeException('Tidal not connected');
        }

        if ($conn->expires_at->isBefore(now()->addMinutes(5))) {
            $tokens = $this->postForm('/oauth2/token', [
                'grant_type' => 'refresh_token',
                'refresh_token' => $conn->refresh_token,
                'client_id' => $this->clientId,
            ]);

            $conn->access_token = $tokens['access_token'];
            $conn->expires_at = now()->addSeconds($tokens['expires_in']);
            $conn->save();
        }

        return $conn->access_token;
    }

    public function getPlaylists(string $userId, array $mappings): array
    {
        $result = $this->get($userId, '/playlists', 'filter%5Bowners.id%5D=me');

        if ($result === null || ! isset($result['data'])) {
            return [];
        }

        $playlists = [];

        foreach ($result['data'] as $p) {
            $id = $p['id'] ?? '';
            $mapping = null;

            foreach ($mappings as $m) {
                if (($m->source_service === 'tidal' && $m->source_playlist_id === $id)
                    || ($m->target_service === 'tidal' && $m->target_playlist_id === $id)) {
                    $mapping = $m;
                    break;
                }
            }

            $playlists[] = [
                'id' => $id,
                'name' => $p['attributes']['name'] ?? '',
                'trackCount' => $p['attributes']['numberOfItems'] ?? 0,
                'imageUrl' => $p['attributes']['images'][0]['url'] ?? null,
                'isMapped' => $mapping !== null,
                'lastSyncedAt' => $mapping?->last_synced_at?->toIso8601String(),
                'syncStatus' => $mapping?->last_sync_status ?? 'never',
            ];
        }

        return $playlists;
    }

    public function getPlaylistTracks(string $userId, string $playlistId): array
    {
        $result = $this->get($userId, "/playlists/{$playlistId}/relationships/items", 'include=items');

        if ($result === null || ! isset($result['included'])) {
            return [];
        }

        return array_map(
            fn (array $t) => $this->mapTrack($t),
            array_filter($result['included'], fn (array $item) => ($item['type'] ?? '') === 'tracks')
        );
    }

    public function createPlaylist(string $userId, string $name): string
    {
        $response = $this->post($userId, "/playlists?countryCode={$this->countryCode}", [
            'data' => [
                'type' => 'playlists',
                'attributes' => [
                    'name' => $name,
                    'description' => 'Synced by PlaylistSync',
                    'privacy' => 'PRIVATE',
                ],
            ],
        ]);

        $this->ensureSuccess($response, "Tidal create playlist '{$name}'");
        $body = json_decode((string) $response->getBody(), true) ?? [];

        return $body['data']['id'] ?? '';
    }

    public function addTracks(string $userId, string $playlistId, array $trackIds): void
    {
        foreach (array_chunk($trackIds, 50) as $chunk) {
            $response = $this->post($userId, "/playlists/{$playlistId}/relationships/items", [
                'data' => array_map(fn (string $id) => ['type' => 'tracks', 'id' => $id], $chunk),
            ]);

            $this->ensureSuccess($response, "Tidal add tracks to {$playlistId}");
        }
    }

    public function searchTrack(string $userId, string $name, string $artist, ?string $isrc): ?array
    {
        if (! empty($isrc)) {
            $isrcResult = $this->get($userId, '/tracks', 'filter%5Bisrc%5D='.rawurlencode($isrc).'&include=artists');
            $isrcTrack = $isrcResult['data'][0] ?? null;
            if ($isrcTrack !== null) {
                return $this->mapTrack($isrcTrack);
            }
        }

        $query = rawurlencode($name.' '.$artist);
        $result = $this->get($userId, "/searchresults/{$query}", 'include=tracks&limit=5');

        $track = $result['included'][0] ?? null;

        return $track === null ? null : $this->mapTrack($track);
    }

    public function getPlaylistById(string $userId, string $playlistId): array
    {
        try {
            $token = $this->accessToken($userId);
        } catch (Throwable) {
            $token = $this->clientCredentialsToken();
        }

        $playlist = $this->getJsonApi($token, "/playlists/{$playlistId}?countryCode={$this->countryCode}");
        $items = $this->getJsonApi($token, "/playlists/{$playlistId}/relationships/items?countryCode={$this->countryCode}&include=items");

        $metadata = [
            'id' => $playlistId,
            'name' => $playlist['data']['attributes']['name'] ?? 'Unknown Playlist',
            'trackCount' => $playlist['data']['attributes']['numberOfItems'] ?? 0,
            'imageUrl' => $playlist['data']['attributes']['images'][0]['url'] ?? null,
            'isMapped' => false,
            'lastSyncedAt' => null,
            'syncStatus' => 'never',
        ];

        $tracks = array_map(fn (array $t) => $this->mapTrack($t), $items['included'] ?? []);

        return [$metadata, $tracks];
    }

    public function clientCredentialsToken(): string
    {
        if ($this->clientSecret === '') {
            throw new RuntimeException(
                'Tidal client credentials not configured. '
                .'Set TIDAL_CLIENT_SECRET to enable public playlist import.'
            );
        }

        $token = $this->postForm('/oauth2/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ]);

        return $token['access_token'];
    }

    private function mapTrack(array $t): array
    {
        $attributes = $t['attributes'] ?? [];

        return [
            'id' => $t['id'] ?? '',
            'name' => $attributes['title'] ?? '',
            'artist' => $attributes['artistName'] ?? '',
            'album' => $attributes['album']['title'] ?? null,
            'isrc' => $attributes['isrc'] ?? null,
            'imageUrl' => $attributes['album']['imageUrl'] ?? null,
            'durationMs' => ($attributes['durationSeconds'] ?? 0) * 1000,
        ];
    }

    private function get(string $userId, string $path, ?string $extraQuery = null): ?array
    {
        $token = $this->accessToken($userId);
        $separator = str_contains($path, '?') ? '&' : '?';
        $full = $path.$separator.'countryCode='.$this->countryCode.($extraQuery !== null ? '&'.$extraQuery : '');

        return $this->getJsonApi($token, $full);
    }

    private function getJsonApi(string $token, string $path): ?array
    {
        try {
            $response = $this->throttler->execute(fn () => $this->http->get(self::BASE_URL.$path, [
                'headers' => [
                    'Authorization' => 'Bearer '.$token,
                    'Accept' => 'application/vnd.api+json',
                ],
                'http_errors' => false,
            ]));
        } catch (GuzzleException $e) {
            throw new RuntimeException('Tidal API request failed: '.$e->getMessage(), 0, $e);
        }

        if ($response->getStatusCode() >= 400) {
            return null;
        }

        return json_decode((string) $response->getBody(), true) ?? null;
    }

    private function post(string $userId, string $path, array $body): ResponseInterface
    {
        $token = $this->accessToken($userId);

        try {
            return $this->throttler->execute(fn () => $this->http->post(self::BASE_URL.$path, [
                'headers' => [
                    'Authorization' => 'Bearer '.$token,
                    'Accept' => 'application/vnd.api+json',
                    'Content-Type' => 'application/vnd.api+json',
                ],
                'json' => $body,
                'http_errors' => false,
            ]));
        } catch (GuzzleException $e) {
            throw new RuntimeException('Tidal API request failed: '.$e->getMessage(), 0, $e);
        }
    }

    private function postForm(string $path, array $params): array
    {
        try {
            $response = $this->http->post(self::AUTH_URL.$path, [
                'form_params' => $params,
                'headers' => ['Referer' => 'https://login.tidal.com/'],
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Tidal auth request failed: '.$e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status >= 400) {
            throw new RuntimeException("Tidal token exchange failed ({$status}): {$body}");
        }

        return json_decode($body, true) ?? [];
    }

    private function ensureSuccess(ResponseInterface $response, string $what): void
    {
        if ($response->getStatusCode() >= 400) {
            throw new RuntimeException("{$what} failed: ".(string) $response->getBody());
        }
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
