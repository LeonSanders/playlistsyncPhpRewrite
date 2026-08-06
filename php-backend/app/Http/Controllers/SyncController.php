<?php

namespace App\Http\Controllers;

use App\Enums\SyncDirection;
use App\Jobs\PlaylistSyncJob;
use App\Models\SyncLog;
use App\Models\SyncMapping;
use App\Services\SyncService;
use Illuminate\Http\Request;

class SyncController extends Controller
{
    public function __construct(
        private SyncService $syncService,
    ) {}

    public function mappings(Request $request)
    {
        $userId = $request->cookie('user_id') ?? '';
        if ($userId === '') {
            return response()->noContent(401);
        }

        $mappings = SyncMapping::where('user_id', $userId)->get()->all();

        return response()->json(array_map(fn (SyncMapping $m) => $this->mappingDto($m), $mappings));
    }

    public function createMapping(Request $request)
    {
        $userId = $request->cookie('user_id') ?? '';
        if ($userId === '') {
            return response()->noContent(401);
        }

        $sourceService = (string) $request->json('sourceService');
        $targetService = (string) $request->json('targetService');
        if (! in_array($sourceService, ['spotify', 'tidal'], true)
            || ! in_array($targetService, ['spotify', 'tidal'], true)) {
            return response('Invalid service', 400);
        }

        $direction = SyncDirection::parse((string) $request->json('direction', ''));
        if ($direction === null) {
            return response('Invalid direction', 400);
        }

        $mapping = SyncMapping::create([
            'user_id' => $userId,
            'source_service' => $sourceService,
            'source_playlist_id' => (string) $request->json('sourcePlaylistId'),
            'target_service' => $targetService,
            'target_playlist_id' => (string) $request->json('targetPlaylistId'),
            'direction' => $direction->value,
            'auto_sync' => (bool) $request->json('autoSync', true),
        ]);

        return response()->json($mapping->id, 201);
    }

    public function updateMapping(Request $request, int $id)
    {
        $userId = $request->cookie('user_id') ?? '';
        $mapping = SyncMapping::where('id', $id)->where('user_id', $userId)->first();
        if ($mapping === null) {
            return response()->noContent(404);
        }

        $autoSync = $request->json('autoSync');
        if ($autoSync !== null) {
            $mapping->auto_sync = (bool) $autoSync;
        }

        $direction = $request->json('direction');
        if ($direction !== null) {
            $parsed = SyncDirection::parse((string) $direction);
            if ($parsed === null) {
                return response('Invalid direction', 400);
            }
            $mapping->direction = $parsed->value;
        }

        $mapping->save();

        return response()->noContent();
    }

    public function deleteMapping(Request $request, int $id)
    {
        $userId = $request->cookie('user_id') ?? '';
        $mapping = SyncMapping::where('id', $id)->where('user_id', $userId)->first();
        if ($mapping === null) {
            return response()->noContent(404);
        }

        $mapping->delete();

        return response()->noContent();
    }

    public function triggerSync(Request $request, int $id)
    {
        $userId = $request->cookie('user_id') ?? '';
        if ($userId === '') {
            return response()->noContent(401);
        }

        $mapping = SyncMapping::where('id', $id)->where('user_id', $userId)->first();
        if ($mapping === null) {
            return response()->noContent(404);
        }

        return response()->json($this->syncService->syncMapping($id, $userId, 'Manual'));
    }

    public function status(Request $request, int $id)
    {
        $userId = $request->cookie('user_id') ?? '';
        if ($userId === '') {
            return response()->noContent(401);
        }

        $mapping = SyncMapping::where('id', $id)->where('user_id', $userId)->first();
        if ($mapping === null) {
            return response()->noContent(404);
        }

        return response()->json($this->syncService->getTrackSyncStatus($userId, $id));
    }

    public function logs(Request $request)
    {
        $userId = $request->cookie('user_id') ?? '';
        if ($userId === '') {
            return response()->noContent(401);
        }

        $mappingId = $request->query('mappingId');
        $limit = (int) $request->query('limit', 20);

        $query = SyncLog::where('user_id', $userId);
        if ($mappingId !== null) {
            $query->where('mapping_id', (int) $mappingId);
        }

        $logs = $query->orderByDesc('started_at')->limit($limit)->get()->all();

        return response()->json(array_map(fn (SyncLog $l) => $this->logDto($l), $logs));
    }

    public function fromTracks(Request $request)
    {
        $userId = $request->cookie('user_id') ?? '';
        if ($userId === '') {
            return response()->noContent(401);
        }

        $targetService = (string) $request->json('targetService');
        if (! in_array($targetService, ['spotify', 'tidal'], true)) {
            return response('Invalid target service', 400);
        }

        $result = $this->syncService->syncFromTracks(
            $userId,
            $request->json('sourceTracks', []),
            $targetService,
            (string) $request->json('targetPlaylistId', ''),
            (string) $request->json('targetPlaylistName', ''),
        );

        return response()->json($result);
    }

    public function webhookSpotify(Request $request)
    {
        $challenge = $request->json('challenge');
        if ($challenge !== null) {
            return response()->json(['challenge' => $challenge]);
        }

        foreach ($request->json('items', []) ?? [] as $item) {
            $uri = $item['uri'] ?? '';
            $parts = explode(':', $uri);
            $playlistId = end($parts);
            if ($playlistId === '') {
                continue;
            }

            $affected = SyncMapping::where('source_playlist_id', $playlistId)
                ->orWhere('target_playlist_id', $playlistId)
                ->get();

            foreach ($affected as $mapping) {
                PlaylistSyncJob::dispatch($mapping->id, $mapping->user_id);
            }
        }

        return response()->json([], 202);
    }

    private function mappingDto(SyncMapping $mapping): array
    {
        return [
            'id' => $mapping->id,
            'sourceService' => $mapping->source_service,
            'sourcePlaylistId' => $mapping->source_playlist_id,
            'sourcePlaylistName' => $mapping->source_playlist_name,
            'targetService' => $mapping->target_service,
            'targetPlaylistId' => $mapping->target_playlist_id,
            'targetPlaylistName' => $mapping->target_playlist_name,
            'direction' => $mapping->direction,
            'autoSync' => (bool) $mapping->auto_sync,
            'lastSyncedAt' => $mapping->last_synced_at?->toIso8601String(),
            'lastSyncStatus' => $mapping->last_sync_status,
        ];
    }

    private function logDto(SyncLog $log): array
    {
        return [
            'id' => $log->id,
            'mappingId' => $log->mapping_id,
            'userId' => $log->user_id,
            'startedAt' => $log->started_at?->toIso8601String(),
            'completedAt' => $log->completed_at?->toIso8601String(),
            'tracksAdded' => $log->tracks_added,
            'tracksRemoved' => $log->tracks_removed,
            'tracksSkipped' => $log->tracks_skipped,
            'errorMessage' => $log->error_message,
            'trigger' => $log->trigger,
        ];
    }
}
