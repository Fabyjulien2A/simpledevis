<?php

use App\Services\SuperPdp\SandboxDatabaseIsolation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if ($this->sandbox()) {
            DB::connection()->getSchemaBuilder()->create('sandbox_invoice_emission_controls', function (Blueprint $table) {
                $table->foreignId('invoice_id')->primary()->constrained()->restrictOnDelete();
                $table->json('approval')->nullable();
                $table->string('revalidation_reference', 512)->nullable();
            });
        }
    }

    public function down(): void
    {
        if ($this->sandbox()) {
            DB::connection()->getSchemaBuilder()->dropIfExists('sandbox_invoice_emission_controls');
        }
    }

    private function sandbox(): bool
    {
        return app()->environment('sandbox') && config('app.env') === 'sandbox'
            && config('app.url') === 'http://127.0.0.1:8000'
            && app()->bound(SandboxDatabaseIsolation::class)
            && DB::connection()->getName() === SandboxDatabaseIsolation::CONNECTION
            && DB::connection()->getDatabaseName() === SandboxDatabaseIsolation::DATABASE;
    }
};
