<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;
use MongoDB\Laravel\Schema\Builder as MongoBuilder;

return new class extends Migration
{
    public function up(): void
    {
        // The validator rejects malformed events at the database (docs/architecture/audit.md#immutability).
        $schema = Schema::connection('mongodb');
        assert($schema instanceof MongoBuilder);

        $schema->create('audit_events', function (Blueprint $collection) {
            $collection->index(['project_id' => 1, 'occurred_at' => -1]);
            $collection->index(['subject.id' => 1, 'occurred_at' => -1]);
            $collection->index(['team_id' => 1, 'occurred_at' => -1]);
            $collection->index(['actor.id' => 1, 'occurred_at' => -1]);
        }, [
            'validator' => ['$jsonSchema' => [
                'bsonType' => 'object',
                'required' => ['action', 'actor', 'occurred_at', 'subject', 'schema_version'],
                'properties' => [
                    'action' => ['bsonType' => 'string'],
                    'actor' => ['bsonType' => 'object', 'required' => ['type', 'display']],
                    'occurred_at' => ['bsonType' => 'date'],
                    'subject' => ['bsonType' => 'object', 'required' => ['type', 'id', 'label']],
                    'schema_version' => ['bsonType' => 'int'],
                ],
            ]],
        ]);

        Schema::create('projects', function (Blueprint $collection) {
            $collection->unique(['team_id' => 1, 'slug' => 1]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('projects');
        Schema::dropIfExists('audit_events');
    }
};
