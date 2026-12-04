<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_subscription_webhook_receipts', function (Blueprint $table) {
            $table->string('event_id')->primary();
            $table->string('subscription_id')->index();
            $table->timestamp('processed_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('stripe_subscription_webhook_receipts')
            && DB::table('stripe_subscription_webhook_receipts')->exists()) {
            throw new RuntimeException('Le registre Stripe contient des reçus à conserver.');
        }
        Schema::dropIfExists('stripe_subscription_webhook_receipts');
    }
};
