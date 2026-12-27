<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

/** The editor's cursor sort: namespace, key, then ID, within a project. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('translation_keys', function (Blueprint $collection) {
            $collection->index(['project_id' => 1, 'namespace' => 1, 'key' => 1, '_id' => 1]);
        });
    }

    public function down(): void
    {
        Schema::table('translation_keys', function (Blueprint $collection) {
            $collection->dropIndex(['project_id' => 1, 'namespace' => 1, 'key' => 1, '_id' => 1]);
        });
    }
};
