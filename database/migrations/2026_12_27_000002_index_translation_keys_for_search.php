<?php

use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

/**
 * Editor search: a native text index on the key name, description and search_values (the texts of the project's
 * languages), then a backfill of search_values on existing keys. Works on any MongoDB, Atlas or not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('translation_keys', function (Blueprint $collection) {
            $collection->index(
                ['key' => 'text', 'description' => 'text', 'search_values' => 'text'],
                'translation_keys_search',
                options: [
                    'weights' => TranslationKey::SEARCH_WEIGHTS,
                    // Texts come in every language: no English stemming or stop words.
                    'default_language' => 'none',
                ],
            );
        });

        foreach (Project::all() as $project) {
            TranslationKey::reindexSearch($project);
        }
    }

    public function down(): void
    {
        Schema::table('translation_keys', function (Blueprint $collection) {
            $collection->dropIndex('translation_keys_search');
        });
        TranslationKey::query()->update(['$unset' => ['search_values' => '']]);
    }
};
