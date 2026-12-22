<?php

use App\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Quotations plus the invoice tables they convert into. The invoice tables are created here so a quotation
| can be converted now; the invoice lifecycle (approve, send, PDF) arrives in the next overlay.
| Money is stored as integer minor units. Customers are referenced by customer_id ONLY: no contact
| details are ever copied from Core's directory.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_sequences', function (Blueprint $t) {
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('key', 20);
            $t->unsignedBigInteger('next_value');
            $t->primary(['tenant_id', 'key']);
        });
        Rls::enable('financial_sequences');

        Schema::create('financial_invoices', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('reference', 20);
            $t->unsignedBigInteger('customer_id');
            $t->char('currency', 3);
            $t->string('status', 12)->default('draft');
            $t->unsignedBigInteger('quotation_id')->nullable();
            $t->bigInteger('subtotal_minor');
            $t->bigInteger('tax_minor');
            $t->bigInteger('total_minor');
            $t->bigInteger('paid_total_minor')->default(0);
            $t->date('due_date')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'reference']);
            $t->index(['tenant_id', 'status']);
            $t->index(['tenant_id', 'customer_id']);
        });
        DB::statement("ALTER TABLE financial_invoices ADD CONSTRAINT financial_invoice_status CHECK (status IN ('draft','approved','sent','part_paid','paid','overdue','cancelled'))");
        DB::statement('ALTER TABLE financial_invoices ADD CONSTRAINT financial_invoice_amounts CHECK (subtotal_minor >= 0 AND tax_minor >= 0 AND total_minor = subtotal_minor + tax_minor AND paid_total_minor >= 0)');
        // The database refuses an over-payment and a Paid invoice that is not fully paid.
        DB::statement('ALTER TABLE financial_invoices ADD CONSTRAINT financial_invoice_not_overpaid CHECK (paid_total_minor <= total_minor)');
        DB::statement("ALTER TABLE financial_invoices ADD CONSTRAINT financial_invoice_paid_in_full CHECK (status <> 'paid' OR paid_total_minor >= total_minor)");
        Rls::enable('financial_invoices');

        Schema::create('financial_invoice_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignId('invoice_id')->constrained('financial_invoices')->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('description', 255);
            $t->decimal('quantity', 12, 3);
            $t->bigInteger('unit_price_minor');
            $t->bigInteger('net_minor');
        });
        Rls::enable('financial_invoice_lines');

        Schema::create('financial_invoice_taxes', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignId('invoice_id')->constrained('financial_invoices')->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('name', 100);
            $t->decimal('rate', 7, 4);
            $t->boolean('is_compound');
            $t->bigInteger('base_minor');
            $t->bigInteger('amount_minor');
        });
        Rls::enable('financial_invoice_taxes');

        Schema::create('financial_quotations', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('reference', 20);
            $t->unsignedBigInteger('customer_id');
            $t->char('currency', 3);
            $t->string('status', 10)->default('draft');
            $t->date('valid_until');
            $t->bigInteger('subtotal_minor');
            $t->bigInteger('tax_minor');
            $t->bigInteger('total_minor');
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('declined_at')->nullable();
            $t->foreignId('converted_invoice_id')->nullable()->constrained('financial_invoices')->nullOnDelete();
            $t->timestamps();
            $t->unique(['tenant_id', 'reference']);
            $t->index(['tenant_id', 'status']);
        });
        DB::statement("ALTER TABLE financial_quotations ADD CONSTRAINT financial_quotation_status CHECK (status IN ('draft','sent','accepted','declined'))");
        DB::statement('ALTER TABLE financial_quotations ADD CONSTRAINT financial_quotation_amounts CHECK (subtotal_minor >= 0 AND tax_minor >= 0 AND total_minor = subtotal_minor + tax_minor)');
        // Only an accepted quotation can have been converted.
        DB::statement("ALTER TABLE financial_quotations ADD CONSTRAINT financial_quotation_convert_needs_accept CHECK (converted_invoice_id IS NULL OR status = 'accepted')");
        Rls::enable('financial_quotations');

        Schema::create('financial_quotation_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignId('quotation_id')->constrained('financial_quotations')->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('description', 255);
            $t->decimal('quantity', 12, 3);
            $t->bigInteger('unit_price_minor');
            $t->bigInteger('net_minor');
        });
        Rls::enable('financial_quotation_lines');

        Schema::create('financial_quotation_taxes', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignId('quotation_id')->constrained('financial_quotations')->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('name', 100);
            $t->decimal('rate', 7, 4);
            $t->boolean('is_compound');
            $t->bigInteger('base_minor');
            $t->bigInteger('amount_minor');
        });
        Rls::enable('financial_quotation_taxes');
    }

    public function down(): void
    {
        foreach (['financial_quotation_taxes', 'financial_quotation_lines', 'financial_quotations', 'financial_invoice_taxes', 'financial_invoice_lines', 'financial_invoices', 'financial_sequences'] as $table) {
            Rls::disable($table);
            Schema::dropIfExists($table);
        }
    }
};
