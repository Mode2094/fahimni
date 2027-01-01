<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A teacher-named folder in the independent library («المكتبة»).
 *
 * Membership is stored on the file's `category` by folder name, so this row is
 * what lets an empty folder exist, be renamed, or be deleted without touching
 * the stored documents themselves.
 */
class LibraryFolder extends Model
{
    use BelongsToTenant, HasFactory, HasUuid;

    protected $fillable = ['tenant_id', 'name', 'sort_order'];

    protected $casts = [
        'sort_order' => 'integer',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
