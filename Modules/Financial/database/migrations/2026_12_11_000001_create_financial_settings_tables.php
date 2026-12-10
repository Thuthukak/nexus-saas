<?php

use App\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_tax_rates', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('name', 100);
            $t->decimal('rate', 7, 4);                       // percent, e.g. 15.0000
            $t->boolean('is_compound')->default(false);
            $t->boolean('is_default')->default(false);
            $t->unsignedInteger('sort_order')->default(0);    // application order; compound rates come last
            $t->timestamps();
            $t->index(['tenant_id', 'sort_order']);
        });
        DB::statement('ALTER TABLE financial_tax_rates ADD CONSTRAINT financial_tax_rate_nonneg CHECK (rate >= 0)');
        // Only one default tax rate per tenant, enforced by the database.
        DB::statement('CREATE UNIQUE INDEX financial_tax_one_default ON financial_tax_rates (tenant_id) WHERE is_default');
        DB::statement('CREATE UNIQUE INDEX financial_tax_unique_name ON financial_tax_rates (tenant_id, lower(name))');
        Rls::enable('financial_tax_rates');

        Schema::create('financial_gateway_configs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('gateway', 20);
            $t->text('api_key');                              // encrypted by the model cast
            $t->text('api_secret');                           // encrypted by the model cast
            $t->string('key_hint', 12)->nullable();           // masked reference, e.g. "••••3f9a"
            $t->boolean('is_enabled')->default(false);
            $t->timestamp('validated_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'gateway']);
        });
        DB::statement("ALTER TABLE financial_gateway_configs ADD CONSTRAINT financial_gateway_known CHECK (gateway IN ('paysharp','paystack'))");
        Rls::enable('financial_gateway_configs');
    }

    public function down(): void
    {
        Rls::disable('financial_gateway_configs');
        Rls::disable('financial_tax_rates');
        Schema::dropIfExists('financial_gateway_configs');
        Schema::dropIfExists('financial_tax_rates');
    }
};
