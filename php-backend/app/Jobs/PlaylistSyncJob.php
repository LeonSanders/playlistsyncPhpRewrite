<?php

namespace App\Jobs;

use App\Services\SyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PlaylistSyncJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public int $mappingId,
        public string $userId,
    ) {}

    public function handle(SyncService $syncService): void
    {
        $syncService->syncMapping($this->mappingId, $this->userId, 'Scheduled');
    }
}
