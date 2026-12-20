<?php

use App\Models\WebhookDelivery;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_deliveries', function (Blueprint $collection) {
            $collection->index(['webhook_id' => 1, 'attempted_at' => -1]);
            $collection->expire('attempted_at', WebhookDelivery::KEEP_DAYS * 86400);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
    }
};
