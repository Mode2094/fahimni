<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-account feature overrides.
 *
 * A tenant's entitlements normally come from its plan (`plan_features`).
 * Support sometimes needs to change ONE limit for ONE account (raise an exam
 * cap, comp a feature) without touching the shared plan — which would change
 * it for every customer on that plan. This table holds those exceptions: the
 * PlanEngine merges them over the plan's features, so every downstream gate
 * (QuotaService, dashboards, mobile) sees the effective value with no parallel
 * enforcement path.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_feature_overrides', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('feature_key', 100);
            $table->string('feature_value');
            $table->timestampsTz();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unique(['tenant_id', 'feature_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_feature_overrides');
    }
};
