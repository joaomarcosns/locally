<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('releases', function (Blueprint $collection) {
            $collection->unique(['project_id' => 1, 'name' => 1]);
        });

        Schema::create('release_files', function (Blueprint $collection) {
            $collection->unique(['release_id' => 1, 'locale' => 1]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('release_files');
        Schema::dropIfExists('releases');
    }
};
