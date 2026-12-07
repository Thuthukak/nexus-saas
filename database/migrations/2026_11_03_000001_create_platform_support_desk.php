<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Platform support desk (control plane, central tables, no RLS). The operator's own tickets about tenant accounts:
| entirely separate from the tenant-facing Support module that tenants use for their own customers.
*/
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SEQUENCE platform_ticket_number_seq START 1');

        Schema::create('platform_tickets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('number', 20)->unique();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('subject', 200);
            $t->text('description');
            $t->string('priority', 10)->default('medium');
            $t->string('status', 12)->default('new');
            $t->string('source', 10);                                                   // operator | tenant
            $t->unsignedBigInteger('raised_by_user_id')->nullable();                    // workspace user (tenant-side raise); no FK: users live under RLS
            $t->foreignId('created_by_operator_id')->nullable()->constrained('operators')->nullOnDelete();
            $t->foreignId('assigned_operator_id')->nullable()->constrained('operators')->nullOnDelete();
            $t->timestamps();
            $t->timestamp('resolved_at')->nullable();
            $t->index(['status', 'priority']);
            $t->index(['tenant_id', 'created_at']);
        });
        DB::statement("ALTER TABLE platform_tickets ADD CONSTRAINT platform_tickets_priority_check CHECK (priority IN ('low','medium','high','critical'))");
        DB::statement("ALTER TABLE platform_tickets ADD CONSTRAINT platform_tickets_status_check CHECK (status IN ('new','in_progress','pending','resolved'))");
        DB::statement("ALTER TABLE platform_tickets ADD CONSTRAINT platform_tickets_source_check CHECK (source IN ('operator','tenant'))");

        Schema::create('platform_ticket_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('ticket_id')->constrained('platform_tickets')->cascadeOnDelete();
            $t->string('kind', 10);                                                     // comment | status
            $t->string('author', 10);                                                   // operator | tenant | system
            $t->foreignId('operator_id')->nullable()->constrained('operators')->nullOnDelete();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->text('body')->nullable();
            $t->boolean('is_internal')->default(false);                                 // internal notes are never shown to the tenant
            $t->string('from_status', 12)->nullable();
            $t->string('to_status', 12)->nullable();
            $t->timestamp('created_at');
            $t->index(['ticket_id', 'id']);
        });
        DB::statement("ALTER TABLE platform_ticket_entries ADD CONSTRAINT platform_ticket_entries_kind_check CHECK (kind IN ('comment','status'))");
        DB::statement("ALTER TABLE platform_ticket_entries ADD CONSTRAINT platform_ticket_entries_author_check CHECK (author IN ('operator','tenant','system'))");
        DB::statement("ALTER TABLE platform_ticket_entries ADD CONSTRAINT platform_ticket_entries_internal_check CHECK (NOT (is_internal AND author = 'tenant'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_ticket_entries');
        Schema::dropIfExists('platform_tickets');
        DB::statement('DROP SEQUENCE IF EXISTS platform_ticket_number_seq');
    }
};
