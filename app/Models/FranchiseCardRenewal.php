<?php

namespace App\Models;

use App\Traits\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A renewal done in the franchise panel. The amount is franchise income in full (no staff
 * commission); when a staff member renewed, they hand the whole amount over to the owner.
 */
class FranchiseCardRenewal extends Model
{
    use HasUlid, SoftDeletes;

    protected $fillable = ['franchise_id', 'agent_card_id', 'renewed_by_id', 'validity_plan_id', 'plan_label', 'amount', 'renewed_on'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'renewed_on' => 'date'];
    }

    public function card(): BelongsTo
    {
        return $this->belongsTo(AgentCard::class, 'agent_card_id');
    }

    public function renewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'renewed_by_id');
    }
}
