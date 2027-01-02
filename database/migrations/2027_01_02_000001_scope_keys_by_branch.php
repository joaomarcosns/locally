<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

/**
 * Translation branches (data-model.md#branches): a key name is unique per branch, and a file's import baselines
 * are kept per branch. Existing keys and baselines have no branch field, which is main, so nothing is rewritten.
 * Safe to run again after a failure: the new index is built first (creating an existing index is a no-op), then
 * the old one is dropped if it is still there. Uniqueness is enforced at every step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('translation_keys', function (Blueprint $collection) {
            $collection->unique(['project_id' => 1, 'branch' => 1, 'namespace' => 1, 'key' => 1]);
            $collection->dropIndexIfExists(['project_id' => 1, 'namespace' => 1, 'key' => 1]);
        });

        Schema::table('import_baselines', function (Blueprint $collection) {
            $collection->unique(['project_id' => 1, 'branch' => 1, 'source' => 1, 'locale' => 1, 'key' => 1]);
            $collection->dropIndexIfExists(['project_id' => 1, 'source' => 1, 'locale' => 1, 'key' => 1]);
        });
    }

    /** Fails while a branch holds a key name main also has: merge or delete the branch first. */
    public function down(): void
    {
        Schema::table('translation_keys', function (Blueprint $collection) {
            $collection->unique(['project_id' => 1, 'namespace' => 1, 'key' => 1]);
            $collection->dropIndexIfExists(['project_id' => 1, 'branch' => 1, 'namespace' => 1, 'key' => 1]);
        });

        Schema::table('import_baselines', function (Blueprint $collection) {
            $collection->unique(['project_id' => 1, 'source' => 1, 'locale' => 1, 'key' => 1]);
            $collection->dropIndexIfExists(['project_id' => 1, 'branch' => 1, 'source' => 1, 'locale' => 1, 'key' => 1]);
        });
    }
};
