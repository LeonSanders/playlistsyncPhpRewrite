<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_connections', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('service');
            $table->text('access_token');
            $table->text('refresh_token')->default('');
            $table->timestamp('expires_at');
            $table->string('service_user_id')->default('');
            $table->string('display_name')->default('');
            $table->timestamps();

            $table->unique(['user_id', 'service']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_connections');
    }
};
