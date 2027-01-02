<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        // One repository per project.
        Schema::create('github_connections', function (Blueprint $collection) {
            $collection->unique('project_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('github_connections');
    }
};
