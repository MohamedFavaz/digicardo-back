<?php

namespace App\Models;

use App\Traits\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Money a franchise staff member handed to the owner (pending until the owner confirms). */
class FranchiseCashHandover extends Model
{
    use HasUlid, SoftDeletes;

    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const REJECTED = 'rejected';

    protected $fillable = ['franchise_id', 'staff_id', 'amount', 'method', 'note', 'handed_on', 'status', 'reject_reason', 'decided_at'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'handed_on' => 'date:Y-m-d', 'decided_at' => 'datetime'];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }
}
