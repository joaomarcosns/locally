<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('translation_keys', function (Blueprint $collection) {
            $collection->index(['project_id' => 1, 'tags' => 1]);
        });
    }

    public function down(): void
    {
        Schema::table('translation_keys', function (Blueprint $collection) {
            $collection->dropIndex(['project_id' => 1, 'tags' => 1]);
        });
    }
};
