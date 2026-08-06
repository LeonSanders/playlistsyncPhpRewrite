<?php

namespace App\Http\Controllers;

use App\Models\SyncMapping;
use App\Services\SpotifyService;
use App\Services\TidalService;
use Illuminate\Http\Request;
use Throwable;

class PlaylistsController extends Controller
{
    public function __construct(
        private SpotifyService $spotify,
        private TidalService $tidal,
    ) {}

    public function spotify(Request $request)
    {
        $userId = $request->cookie('user_id') ?? '';
        if ($userId === '') {
            return response()->noContent(401);
        }

        $mappings = SyncMapping::where('user_id', $userId)->get()->all();

        return response()->json($this->spotify->getPlaylists($userId, $mappings));
    }

    public function tidal(Request $request)
    {
        $userId = $request->cookie('user_id') ?? '';
        if ($userId === '') {
            return response()->noContent(401);
        }

        $mappings = SyncMapping::where('user_id', $userId)->get()->all();

        return response()->json($this->tidal->getPlaylists($userId, $mappings));
    }

    public function tracks(Request $request, string $service, string $playlistId)
    {
        $userId = $request->cookie('user_id') ?? '';
        if ($userId === '') {
            return response()->noContent(401);
        }

        if (! in_array($service, ['spotify', 'tidal'], true)) {
            return response('Invalid service', 400);
        }

        $tracks = $service === 'spotify'
            ? $this->spotify->getPlaylistTracks($userId, $playlistId)
            : $this->tidal->getPlaylistTracks($userId, $playlistId);

        return response()->json($tracks);
    }

    public function fromUrl(Request $request)
    {
        $userId = $request->cookie('user_id') ?? '';

        $parsed = $this->parsePlaylistUrl((string) $request->json('url'));
        if ($parsed === null) {
            return response(
                "Couldn't parse a playlist ID from that URL. Expected a Spotify or Tidal playlist link.",
                400
            );
        }

        [$service, $playlistId] = $parsed;

        try {
            [$metadata, $tracks] = $service === 'spotify'
                ? $this->spotify->getPlaylistById($userId, $playlistId)
                : $this->tidal->getPlaylistById($userId, $playlistId);

            return response()->json([
                'service' => $service,
                'playlistId' => $playlistId,
                'name' => $metadata['name'],
                'trackCount' => $metadata['trackCount'],
                'imageUrl' => $metadata['imageUrl'],
                'tracks' => $tracks,
            ]);
        } catch (Throwable $e) {
            return response('Failed to fetch playlist: '.$e->getMessage(), 400);
        }
    }

    private function parsePlaylistUrl(string $url): ?array
    {
        if ($url === '') {
            return null;
        }

        if (preg_match('#spotify\.com/playlist/([A-Za-z0-9]+)#', $url, $m) === 1) {
            return ['spotify', $m[1]];
        }

        if (preg_match('#tidal\.com(?:/browse)?/playlist/([A-Za-z0-9\-]+)#', $url, $m) === 1) {
            return ['tidal', $m[1]];
        }

        $trimmed = trim($url);

        if (preg_match('#^[A-Za-z0-9]{22}$#', $trimmed) === 1) {
            return ['spotify', $trimmed];
        }

        if (preg_match('#^[0-9a-f\-]{36}$#', $trimmed) === 1) {
            return ['tidal', $trimmed];
        }

        return null;
    }
}
