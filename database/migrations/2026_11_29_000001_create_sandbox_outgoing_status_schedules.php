<?php

use App\Services\SuperPdp\SandboxDatabaseIsolation;
use App\Services\SuperPdp\SandboxEvidenceReader;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function shouldRun(): bool
    {
        return app()->environment('sandbox')
            || (app()->environment('testing') && config('database.default') === 'sqlite'
                && config('database.connections.sqlite.database') === ':memory:');
    }

    public function up(): void
    {
        $schema = $this->sandboxSchema();
        if ($schema === null) {
            return;
        }

        $schema->create('sandbox_outgoing_status_invoices', function (Blueprint $table) {
            $table->foreignId('electronic_invoice_id')->constrained()->cascadeOnDelete();
            $table->primary('electronic_invoice_id');
            $table->dateTime('next_attempt_at')->index();
            $table->unsignedTinyInteger('failures')->default(0);
        });
        $schema->create('sandbox_outgoing_status_connections', function (Blueprint $table) {
            $table->foreignId('superpdp_connection_id')->constrained(indexName: 'sandbox_status_connection_fk')->cascadeOnDelete();
            $table->primary('superpdp_connection_id');
            $table->char('suspended_generation', 64);
        });
        $schema->create('sandbox_outgoing_status_control', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('last_company_id')->default(0);
            $table->dateTime('quota_until')->nullable();
        });
        $schema->getConnection()->table('sandbox_outgoing_status_control')->insert(['id' => 1]);
    }

    public function down(): void
    {
        $schema = $this->sandboxSchema();
        $schema?->dropIfExists('sandbox_outgoing_status_connections');
        $schema?->dropIfExists('sandbox_outgoing_status_invoices');
        $schema?->dropIfExists('sandbox_outgoing_status_control');
    }

    private function sandboxSchema(): ?Builder
    {
        if (app()->environment('sandbox')) {
            SandboxDatabaseIsolation::assertConfiguredScope();
            $db = DB::connection(SandboxDatabaseIsolation::CONNECTION);
            app(SandboxEvidenceReader::class)->assertDatabase($db);

            return $db->getSchemaBuilder();
        }
        if ($this->shouldRun()) {
            $db = DB::connection();
            if ($db->getDatabaseName() === ':memory:' && $db->getDriverName() === 'sqlite') {
                return $db->getSchemaBuilder();
            }
        }

        return null;
    }
};
