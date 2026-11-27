<?php

namespace App\Models;

use App\Traits\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A franchise staff member's commission rule, set by the franchise owner.
 *
 * commission_type 'fixed': commission_value rupees per card.
 * commission_type 'percentage': commission_value % of the card's sale_amount.
 */
class FranchiseStaff extends Model
{
    use HasUlid, SoftDeletes;

    protected $table = 'franchise_staff';

    protected $fillable = ['franchise_id', 'user_id', 'commission_type', 'commission_value'];

    protected function casts(): array
    {
        return ['commission_value' => 'decimal:2'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function franchise(): BelongsTo
    {
        return $this->belongsTo(User::class, 'franchise_id');
    }

    /** Commission for one card with the given sale amount (rounded to paise). */
    public function commissionFor(?float $saleAmount): float
    {
        $value = (float) $this->commission_value;
        if ($this->commission_type === 'percentage') {
            return round(max(0, (float) $saleAmount) * $value / 100, 2);
        }

        return round($value, 2);
    }
}
