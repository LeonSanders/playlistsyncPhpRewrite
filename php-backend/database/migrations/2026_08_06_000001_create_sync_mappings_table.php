<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('source_service');
            $table->string('source_playlist_id');
            $table->string('source_playlist_name')->default('');
            $table->string('target_service');
            $table->string('target_playlist_id');
            $table->string('target_playlist_name')->default('');
            $table->string('direction')->default('Bidirectional');
            $table->boolean('auto_sync')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_sync_status')->default('never');
            $table->timestamps();

            $table->unique(['user_id', 'source_service', 'source_playlist_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_mappings');
    }
};
