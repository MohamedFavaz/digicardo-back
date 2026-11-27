<?php

namespace App\Models;

use App\Traits\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A validity plan the admin has allowed one franchise to sell (one may be its default). */
class FranchisePlan extends Model
{
    use HasUlid;

    protected $fillable = ['franchise_id', 'validity_plan_id', 'is_default'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ValidityPlan::class, 'validity_plan_id');
    }
}
