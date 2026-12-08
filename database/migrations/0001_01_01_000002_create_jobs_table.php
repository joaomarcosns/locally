<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jobs', function (Blueprint $collection) {
            $collection->index(['queue' => 1, 'reserved_at' => 1]);
        });

        // job_batches needs no index; MongoDB creates the collection on first insert.

        Schema::create('failed_jobs', function (Blueprint $collection) {
            $collection->unique('uuid');
            $collection->index(['connection' => 1, 'queue' => 1, 'failed_at' => 1]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jobs');
        Schema::dropIfExists('job_batches');
        Schema::dropIfExists('failed_jobs');
    }
};
