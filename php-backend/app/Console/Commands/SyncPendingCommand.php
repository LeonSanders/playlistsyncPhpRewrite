<?php

namespace App\Console\Commands;

use App\Jobs\PlaylistSyncJob;
use App\Models\SyncMapping;
use Illuminate\Console\Command;

class SyncPendingCommand extends Command
{
    protected $signature = 'sync:pending';

    protected $description = 'Enqueue auto-sync jobs for mappings due for sync';

    public function handle(): int
    {
        $due = SyncMapping::where('auto_sync', true)
            ->where(function ($query) {
                $query->whereNull('last_synced_at')
                    ->orWhere('last_synced_at', '<', now()->subHour());
            })
            ->get();

        $this->info('Auto-sync: '.count($due).' mappings due');

        foreach ($due as $mapping) {
            PlaylistSyncJob::dispatch($mapping->id, $mapping->user_id);
        }

        return self::SUCCESS;
    }
}
