<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhooks', function (Blueprint $collection) {
            $collection->index('project_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhooks');
    }
};
