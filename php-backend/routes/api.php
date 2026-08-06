<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\PlaylistsController;
use App\Http\Controllers\SyncController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::get('status', [AuthController::class, 'status']);
    Route::get('spotify/login', [AuthController::class, 'spotifyLogin']);
    Route::get('spotify/callback', [AuthController::class, 'spotifyCallback']);
    Route::get('tidal/login', [AuthController::class, 'tidalLogin']);
    Route::get('tidal/callback', [AuthController::class, 'tidalCallback']);
    Route::delete('{service}', [AuthController::class, 'disconnect'])
        ->whereIn('service', ['spotify', 'tidal']);
});

Route::prefix('api')->group(function () {
    Route::prefix('playlists')->group(function () {
        Route::get('spotify', [PlaylistsController::class, 'spotify']);
        Route::get('tidal', [PlaylistsController::class, 'tidal']);
        Route::get('{service}/{playlistId}/tracks', [PlaylistsController::class, 'tracks']);
        Route::post('from-url', [PlaylistsController::class, 'fromUrl']);
    });

    Route::prefix('sync')->group(function () {
        Route::get('mappings', [SyncController::class, 'mappings']);
        Route::post('mappings', [SyncController::class, 'createMapping']);
        Route::patch('mappings/{id}', [SyncController::class, 'updateMapping']);
        Route::delete('mappings/{id}', [SyncController::class, 'deleteMapping']);
        Route::post('mappings/{id}/sync', [SyncController::class, 'triggerSync']);
        Route::get('mappings/{id}/status', [SyncController::class, 'status']);
        Route::get('logs', [SyncController::class, 'logs']);
        Route::post('from-tracks', [SyncController::class, 'fromTracks']);
        Route::post('webhook/spotify', [SyncController::class, 'webhookSpotify']);
    });
});
