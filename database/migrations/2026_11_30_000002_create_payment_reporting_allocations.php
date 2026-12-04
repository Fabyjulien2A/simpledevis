<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_reporting_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->json('amounts');
            $table->timestamp('created_at');
            $table->unique(['payment_id', 'revision']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('payment_reporting_allocations') && DB::table('payment_reporting_allocations')->exists()) {
            throw new RuntimeException('Le registre contient des ventilations à conserver.');
        }
        Schema::dropIfExists('payment_reporting_allocations');
    }
};
