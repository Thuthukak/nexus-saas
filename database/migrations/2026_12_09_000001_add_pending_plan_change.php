<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* A plan change requested at the billing processor waits here until the processor's webhook confirms it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_subscriptions', function (Blueprint $t) {
            $t->foreignId('pending_plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $t->string('pending_cycle', 10)->nullable();
            $t->timestamp('pending_requested_at')->nullable();
        });
        DB::statement("ALTER TABLE tenant_subscriptions ADD CONSTRAINT tenant_subscriptions_pending_cycle_check CHECK (pending_cycle IS NULL OR pending_cycle IN ('monthly','annual'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE tenant_subscriptions DROP CONSTRAINT IF EXISTS tenant_subscriptions_pending_cycle_check');
        Schema::table('tenant_subscriptions', fn (Blueprint $t) => $t->dropConstrainedForeignId('pending_plan_id'));
        Schema::table('tenant_subscriptions', fn (Blueprint $t) => $t->dropColumn(['pending_cycle', 'pending_requested_at']));
    }
};
