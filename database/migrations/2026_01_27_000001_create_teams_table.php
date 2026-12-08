<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teams', function (Blueprint $collection) {
            $collection->unique('slug');
        });

        Schema::create('team_members', function (Blueprint $collection) {
            $collection->unique(['team_id' => 1, 'user_id' => 1]);
            $collection->index('user_id');
        });

        Schema::create('team_invitations', function (Blueprint $collection) {
            $collection->unique('code');
            $collection->index(['team_id' => 1, 'email' => 1]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_invitations');
        Schema::dropIfExists('team_members');
        Schema::dropIfExists('teams');
    }
};
