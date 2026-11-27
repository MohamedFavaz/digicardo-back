<?php

namespace App\Models;

use App\Traits\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Commission a franchise owner paid out to one of their staff. */
class FranchiseStaffPayment extends Model
{
    use HasUlid, SoftDeletes;

    protected $fillable = ['franchise_id', 'staff_id', 'amount', 'method', 'note', 'paid_on'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date:Y-m-d'];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }
}
