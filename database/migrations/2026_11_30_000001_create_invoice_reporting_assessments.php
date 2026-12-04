<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_reporting_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->date('period_start');
            $table->date('period_end');
            $table->json('facts');
            $table->json('result');
            $table->timestamp('created_at');
            $table->unique(['invoice_id', 'revision']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('invoice_reporting_assessments') && DB::table('invoice_reporting_assessments')->exists()) {
            throw new RuntimeException('Le registre contient des évaluations à conserver.');
        }
        Schema::dropIfExists('invoice_reporting_assessments');
    }
};
