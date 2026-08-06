<?php

namespace App\Services;

use App\Models\UserConnection;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;
use Throwable;

class SpotifyService
{
    private const AUTH_URL = 'https://accounts.spotify.com';
    private const API_URL = 'https://api.spotify.com';

    private string $clientId;
    private string $clientSecret;
    private string $redirectUri;
    private Client $http;

    public function __construct(array $config)
    {
        $this->clientId = $config['client_id'] ?? '';
        $this->clientSecret = $config['client_secret'] ?? '';
        $this->redirectUri = $config['redirect_uri'] ?? '';
        $this->http = new Client();
    }

    public function getAuthorizationUrl(string $state): string
    {
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'scope' => 'playlist-read-private playlist-read-collaborative playlist-modify-public playlist-modify-private',
            'state' => $state,
        ]);

        return self::AUTH_URL.'/authorize?'.$query;
    }

    public function handleCallback(string $code, string $userId): UserConnection
    {
        $token = $this->authRequest('POST', '/api/token', [
            'form_params' => [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $this->redirectUri,
            ],
            'auth' => [$this->clientId, $this->clientSecret],
        ]);

        $profile = $this->get('/v1/me', $token['access_token']);

        $conn = UserConnection::where('user_id', $userId)->where('service', 'spotify')->first()
            ?? new UserConnection(['user_id' => $userId, 'service' => 'spotify']);

        $conn->access_token = $token['access_token'];
        $conn->refresh_token = $token['refresh_token'] ?? '';
        $conn->expires_at = now()->addSeconds($token['expires_in']);
        $conn->service_user_id = $profile['id'] ?? '';
        $conn->display_name = $profile['display_name'] ?? $profile['id'] ?? '';
        $conn->save();

        return $conn;
    }

    public function accessToken(string $userId): string
    {
        $conn = UserConnection::where('user_id', $userId)->where('service', 'spotify')->first();
        if ($conn === null) {
            throw new RuntimeException('Spotify not connected');
        }

        if ($conn->expires_at->isBefore(now()->addMinutes(5))) {
            $refreshed = $this->authRequest('POST', '/api/token', [
                'form_params' => [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $conn->refresh_token,
                ],
                'auth' => [$this->clientId, $this->clientSecret],
            ]);

            $conn->access_token = $refreshed['access_token'];
            $conn->expires_at = now()->addSeconds($refreshed['expires_in']);
            $conn->save();
        }

        return $conn->access_token;
    }

    public function getPlaylists(string $userId, array $mappings): array
    {
        $token = $this->accessToken($userId);
        $playlists = [];
        $offset = 0;

        do {
            $data = $this->get("/v1/me/playlists?limit=50&offset={$offset}", $token);
            $items = $data['items'] ?? [];

            foreach ($items as $p) {
                $playlists[] = $this->mapPlaylist($p, $mappings);
            }

            $total = $data['total'] ?? count($playlists);
            $offset += count($items);
        } while ($offset < $total);

        return $playlists;
    }

    public function getPlaylistTracks(string $userId, string $playlistId): array
    {
        $token = $this->accessToken($userId);
        $tracks = [];
        $offset = 0;

        do {
            $data = $this->get("/v1/playlists/{$playlistId}/tracks?limit=100&offset={$offset}", $token);
            $items = $data['items'] ?? [];

            foreach ($items as $item) {
                $track = $item['track'] ?? null;
                if ($track === null || ($track['type'] ?? '') !== 'track') {
                    continue;
                }
                $tracks[] = $this->mapTrack($track);
            }

            $total = $data['total'] ?? count($tracks);
            $offset += count($items);
        } while ($offset < $total);

        return $tracks;
    }

    public function createPlaylist(string $userId, string $name): string
    {
        $token = $this->accessToken($userId);
        $profile = $this->get('/v1/me', $token);

        $playlist = $this->post('/v1/users/'.$profile['id'].'/playlists', [
            'name' => $name,
            'description' => 'Synced by PlaylistSync',
            'public' => false,
        ], $token);

        return $playlist['id'] ?? '';
    }

    public function addTracks(string $userId, string $playlistId, array $trackIds): void
    {
        $token = $this->accessToken($userId);

        foreach (array_chunk($trackIds, 100) as $chunk) {
            $uris = array_map(fn (string $id) => "spotify:track:{$id}", $chunk);
            $this->post("/v1/playlists/{$playlistId}/tracks", ['uris' => $uris], $token);
        }
    }

    public function removeTracks(string $userId, string $playlistId, array $trackIds): void
    {
        $token = $this->accessToken($userId);

        foreach (array_chunk($trackIds, 100) as $chunk) {
            $items = array_map(fn (string $id) => ['uri' => "spotify:track:{$id}"], $chunk);
            $this->delete("/v1/playlists/{$playlistId}/tracks", ['tracks' => $items], $token);
        }
    }

    public function searchTrack(string $userId, string $name, string $artist, ?string $isrc): ?array
    {
        $token = $this->accessToken($userId);

        if (! empty($isrc)) {
            $isrcResult = $this->get('/v1/search?type=track&limit=5&q='.rawurlencode("isrc:{$isrc}"), $token);
            $isrcTrack = $isrcResult['tracks']['items'][0] ?? null;
            if ($isrcTrack !== null) {
                return $this->mapTrack($isrcTrack);
            }
        }

        $query = rawurlencode("track:{$name} artist:{$artist}");
        $result = $this->get('/v1/search?type=track&limit=5&q='.$query, $token);
        $track = $result['tracks']['items'][0] ?? null;
        if ($track === null) {
            return null;
        }

        $mapped = $this->mapTrack($track);
        $mapped['isrc'] = null;

        return $mapped;
    }

    public function getPlaylistById(string $userId, string $playlistId): array
    {
        try {
            $token = $this->accessToken($userId);
        } catch (Throwable) {
            $token = $this->clientCredentialsToken();
        }

        $playlist = $this->get('/v1/playlists/'.$playlistId, $token);

        $metadata = [
            'id' => $playlistId,
            'name' => $playlist['name'] ?? '',
            'trackCount' => $playlist['tracks']['total'] ?? 0,
            'imageUrl' => $playlist['images'][0]['url'] ?? null,
            'isMapped' => false,
            'lastSyncedAt' => null,
            'syncStatus' => 'never',
        ];

        $tracks = [];
        $offset = 0;

        do {
            $data = $this->get("/v1/playlists/{$playlistId}/tracks?limit=100&offset={$offset}", $token);
            $items = $data['items'] ?? [];

            foreach ($items as $item) {
                $track = $item['track'] ?? null;
                if ($track === null || ($track['type'] ?? '') !== 'track') {
                    continue;
                }
                $tracks[] = $this->mapTrack($track);
            }

            $total = $data['total'] ?? count($tracks);
            $offset += count($items);
        } while ($offset < $total);

        return [$metadata, $tracks];
    }

    public function clientCredentialsToken(): string
    {
        $body = $this->authRequest('POST', '/api/token', [
            'form_params' => ['grant_type' => 'client_credentials'],
            'auth' => [$this->clientId, $this->clientSecret],
        ]);

        return $body['access_token'];
    }

    private function mapPlaylist(array $p, array $mappings): array
    {
        $id = $p['id'] ?? '';
        $mapping = null;

        foreach ($mappings as $m) {
            if (($m->source_service === 'spotify' && $m->source_playlist_id === $id)
                || ($m->target_service === 'spotify' && $m->target_playlist_id === $id)) {
                $mapping = $m;
                break;
            }
        }

        return [
            'id' => $id,
            'name' => $p['name'] ?? '',
            'trackCount' => $p['tracks']['total'] ?? 0,
            'imageUrl' => $p['images'][0]['url'] ?? null,
            'isMapped' => $mapping !== null,
            'lastSyncedAt' => $mapping?->last_synced_at?->toIso8601String(),
            'syncStatus' => $mapping?->last_sync_status ?? 'never',
        ];
    }

    private function mapTrack(array $t): array
    {
        return [
            'id' => $t['id'] ?? '',
            'name' => $t['name'] ?? '',
            'artist' => implode(', ', array_column($t['artists'] ?? [], 'name')),
            'album' => $t['album']['name'] ?? null,
            'isrc' => $t['external_ids']['isrc'] ?? null,
            'imageUrl' => $t['album']['images'][0]['url'] ?? null,
            'durationMs' => $t['duration_ms'] ?? 0,
        ];
    }

    private function get(string $path, string $token): array
    {
        return $this->request('GET', $path, [
            'headers' => ['Authorization' => 'Bearer '.$token],
        ]);
    }

    private function post(string $path, array $body, string $token): array
    {
        return $this->request('POST', $path, [
            'headers' => [
                'Authorization' => 'Bearer '.$token,
                'Content-Type' => 'application/json',
            ],
            'json' => $body,
        ]);
    }

    private function delete(string $path, array $body, string $token): array
    {
        return $this->request('DELETE', $path, [
            'headers' => [
                'Authorization' => 'Bearer '.$token,
                'Content-Type' => 'application/json',
            ],
            'json' => $body,
        ]);
    }

    private function request(string $method, string $path, array $options): array
    {
        try {
            $response = $this->http->request($method, self::API_URL.$path, $options + [
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Spotify API request failed: '.$e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status >= 400) {
            throw new RuntimeException("Spotify API {$method} {$path} → {$status}: {$body}");
        }

        return $body === '' ? [] : json_decode($body, true) ?? [];
    }

    private function authRequest(string $method, string $path, array $options): array
    {
        try {
            $response = $this->http->request($method, self::AUTH_URL.$path, $options + [
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Spotify auth request failed: '.$e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status >= 400) {
            throw new RuntimeException("Spotify auth {$path} → {$status}: {$body}");
        }

        return json_decode($body, true) ?? [];
    }
}
