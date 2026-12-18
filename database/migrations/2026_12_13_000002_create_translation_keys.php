<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('translation_keys', function (Blueprint $collection) {
            $collection->unique(['project_id', 'namespace', 'key']);
            $collection->index(['project_id' => 1, 'updated_at' => -1]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('translation_keys');
    }
};
