<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_baselines', function (Blueprint $collection) {
            $collection->unique(['project_id' => 1, 'source' => 1, 'locale' => 1, 'key' => 1]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_baselines');
    }
};
