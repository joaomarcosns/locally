<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

/**
 * MongoDB has no columns to declare: migrations only create collections and indexes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $collection) {
            $collection->unique('email');
        });

        Schema::create('password_reset_tokens', function (Blueprint $collection) {
            $collection->unique('email');
        });

        Schema::create('sessions', function (Blueprint $collection) {
            $collection->index('user_id');
            $collection->index('last_activity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
