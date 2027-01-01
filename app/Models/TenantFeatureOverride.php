<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A single per-account feature exception, merged by PlanEngine over the plan's
 * own `plan_features`. See the create migration for the full rationale.
 */
class TenantFeatureOverride extends Model
{
    use BelongsToTenant, HasFactory, HasUuid;

    protected $fillable = [
        'tenant_id', 'feature_key', 'feature_value',
    ];
}
