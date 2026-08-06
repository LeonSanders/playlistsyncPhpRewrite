<?php

namespace App\Services;

use App\Models\SyncLog;
use App\Models\SyncMapping;
use InvalidArgumentException;
use Throwable;

class SyncService
{
    public function __construct(
        private SpotifyService $spotify,
        private TidalService $tidal,
    ) {}

    public function syncMapping(int $mappingId, string $userId, string $trigger): array
    {
        $mapping = SyncMapping::find($mappingId);
        if ($mapping === null) {
            throw new InvalidArgumentException("Mapping {$mappingId} not found");
        }

        $log = new SyncLog([
            'mapping_id' => $mappingId,
            'user_id' => $userId,
            'trigger' => $trigger,
        ]);
        $log->save();

        try {
            $result = match ($mapping->direction) {
                SyncMapping::DIR_SOURCE_TO_TARGET => $this->syncOneWay($userId, $mapping, $mapping->source_service, $mapping->target_service),
                SyncMapping::DIR_TARGET_TO_SOURCE => $this->syncOneWay($userId, $mapping, $mapping->target_service, $mapping->source_service),
                SyncMapping::DIR_BIDIRECTIONAL => $this->syncBidirectional($userId, $mapping),
                default => throw new InvalidArgumentException('Unknown direction'),
            };

            $mapping->last_synced_at = now();
            $mapping->last_sync_status = $result['success'] ? 'synced' : 'error';
            $mapping->save();

            $log->completed_at = now();
            $log->tracks_added = $result['tracksAdded'];
            $log->tracks_removed = $result['tracksRemoved'];
            $log->tracks_skipped = $result['tracksSkipped'];
            $log->save();

            return $result;
        } catch (Throwable $e) {
            logger()->error('Sync failed for mapping {mappingId}', [
                'mappingId' => $mappingId,
                'exception' => $e,
            ]);

            $mapping->last_sync_status = 'error';
            $mapping->save();

            $log->completed_at = now();
            $log->error_message = $e->getMessage();
            $log->save();

            return [
                'success' => false,
                'tracksAdded' => 0,
                'tracksRemoved' => 0,
                'tracksSkipped' => 0,
                'unmatchedCount' => 0,
                'unmatched' => [],
                'error' => $e->getMessage(),
            ];
        }
    }

    private function syncBidirectional(string $userId, SyncMapping $mapping): array
    {
        $sourceTracks = $this->getTracks($userId, $mapping->source_service, $mapping->source_playlist_id);
        $targetTracks = $this->getTracks($userId, $mapping->target_service, $mapping->target_playlist_id);

        $sourceIsrcs = array_values(array_filter(array_map(
            fn (array $t) => $t['isrc'],
            $sourceTracks
        )));
        $targetIsrcs = array_values(array_filter(array_map(
            fn (array $t) => $t['isrc'],
            $targetTracks
        )));

        $onlyInSource = array_values(array_filter($sourceTracks, fn (array $t) => $t['isrc'] === null || ! in_array($t['isrc'], $targetIsrcs, true)));
        $onlyInTarget = array_values(array_filter($targetTracks, fn (array $t) => $t['isrc'] === null || ! in_array($t['isrc'], $sourceIsrcs, true)));

        $addedToTarget = $this->addTracksToService($userId, $mapping->target_service, $mapping->target_playlist_id, $onlyInSource);
        $addedToSource = $this->addTracksToService($userId, $mapping->source_service, $mapping->source_playlist_id, $onlyInTarget);

        return [
            'success' => true,
            'tracksAdded' => $addedToTarget['added'] + $addedToSource['added'],
            'tracksRemoved' => 0,
            'tracksSkipped' => $addedToTarget['skipped'] + $addedToSource['skipped'],
            'unmatchedCount' => count($addedToTarget['unmatched']) + count($addedToSource['unmatched']),
            'unmatched' => [...$addedToTarget['unmatched'], ...$addedToSource['unmatched']],
            'error' => null,
        ];
    }

    private function syncOneWay(string $userId, SyncMapping $mapping, string $fromService, string $toService): array
    {
        $fromPlaylistId = $fromService === $mapping->source_service ? $mapping->source_playlist_id : $mapping->target_playlist_id;
        $toPlaylistId = $fromService === $mapping->source_service ? $mapping->target_playlist_id : $mapping->source_playlist_id;

        $fromTracks = $this->getTracks($userId, $fromService, $fromPlaylistId);
        $toTracks = $this->getTracks($userId, $toService, $toPlaylistId);

        $toIsrcs = array_values(array_filter(array_map(
            fn (array $t) => $t['isrc'],
            $toTracks
        )));

        $toAdd = array_values(array_filter($fromTracks, fn (array $t) => $t['isrc'] === null || ! in_array($t['isrc'], $toIsrcs, true)));

        $result = $this->addTracksToService($userId, $toService, $toPlaylistId, $toAdd);

        return [
            'success' => true,
            'tracksAdded' => $result['added'],
            'tracksRemoved' => 0,
            'tracksSkipped' => $result['skipped'],
            'unmatchedCount' => count($result['unmatched']),
            'unmatched' => $result['unmatched'],
            'error' => null,
        ];
    }

    private function addTracksToService(string $userId, string $service, string $playlistId, array $tracks): array
    {
        $trackIds = [];
        $skipped = 0;
        $unmatched = [];

        foreach ($tracks as $track) {
            $match = $this->searchTrack($userId, $service, $track['name'], $track['artist'], $track['isrc']);
            if ($match !== null) {
                $trackIds[] = $match['id'];
            } else {
                $skipped++;
                $unmatched[] = [
                    'name' => $track['name'],
                    'artist' => $track['artist'],
                    'sourceService' => $service === 'spotify' ? 'tidal' : 'spotify',
                ];
            }
        }

        if (count($trackIds) > 0) {
            if ($service === 'spotify') {
                $this->spotify->addTracks($userId, $playlistId, $trackIds);
            } else {
                $this->tidal->addTracks($userId, $playlistId, $trackIds);
            }
        }

        return [
            'added' => count($trackIds),
            'skipped' => $skipped,
            'unmatched' => $unmatched,
        ];
    }

    public function getTrackSyncStatus(string $userId, int $mappingId): array
    {
        $mapping = SyncMapping::find($mappingId);
        if ($mapping === null) {
            throw new InvalidArgumentException('Mapping not found');
        }

        $sourceTracks = $this->getTracks($userId, $mapping->source_service, $mapping->source_playlist_id);
        $targetTracks = $this->getTracks($userId, $mapping->target_service, $mapping->target_playlist_id);

        $targetIsrcs = array_values(array_filter(array_map(
            fn (array $t) => $t['isrc'],
            $targetTracks
        )));
        $targetNames = array_map(fn (array $t) => strtolower($t['name'].'|'.$t['artist']), $targetTracks);

        return array_map(function (array $t) use ($targetIsrcs, $targetNames) {
            $status = 'missing';
            if ($t['isrc'] !== null && in_array($t['isrc'], $targetIsrcs, true)) {
                $status = 'synced';
            } elseif (in_array(strtolower($t['name'].'|'.$t['artist']), $targetNames, true)) {
                $status = 'synced';
            }

            return ['track' => $t, 'status' => $status];
        }, $sourceTracks);
    }

    public function syncFromTracks(
        string $userId,
        array $sourceTracks,
        string $targetService,
        string $targetPlaylistId,
        string $targetPlaylistName
    ): array {
        if ($targetPlaylistId === '') {
            $targetPlaylistId = $targetService === 'spotify'
                ? $this->spotify->createPlaylist($userId, $targetPlaylistName)
                : $this->tidal->createPlaylist($userId, $targetPlaylistName);
        }

        $existingTracks = $this->getTracks($userId, $targetService, $targetPlaylistId);
        $existingIsrcs = array_values(array_filter(array_map(
            fn (array $t) => $t['isrc'],
            $existingTracks
        )));
        $existingNames = array_map(fn (array $t) => strtolower($t['name'].'|'.$t['artist']), $existingTracks);

        $toAdd = array_values(array_filter($sourceTracks, function (array $t) use ($existingIsrcs, $existingNames) {
            return ($t['isrc'] === null || ! in_array($t['isrc'], $existingIsrcs, true))
                && ! in_array(strtolower($t['name'].'|'.$t['artist']), $existingNames, true);
        }));

        $result = $this->addTracksToService($userId, $targetService, $targetPlaylistId, $toAdd);

        return [
            'success' => true,
            'tracksAdded' => $result['added'],
            'tracksRemoved' => 0,
            'tracksSkipped' => $result['skipped'],
            'unmatchedCount' => count($result['unmatched']),
            'unmatched' => $result['unmatched'],
            'error' => null,
        ];
    }

    private function getTracks(string $userId, string $service, string $playlistId): array
    {
        return $service === 'spotify'
            ? $this->spotify->getPlaylistTracks($userId, $playlistId)
            : $this->tidal->getPlaylistTracks($userId, $playlistId);
    }

    private function searchTrack(string $userId, string $service, string $name, string $artist, ?string $isrc): ?array
    {
        return $service === 'spotify'
            ? $this->spotify->searchTrack($userId, $name, $artist, $isrc)
            : $this->tidal->searchTrack($userId, $name, $artist, $isrc);
    }
}
