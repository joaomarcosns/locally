<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imports', function (Blueprint $collection) {
            $collection->index(['project_id' => 1, 'created_at' => -1]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imports');
    }
};
