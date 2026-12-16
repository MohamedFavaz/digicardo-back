<?php

namespace App\Models;

use App\Traits\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A package a franchise bought: what it is billed (price) and the credits it was given. Name, price
 * and credits are copied from the package, so later catalogue edits never change past purchases.
 * `is_fee` rows mirror the legacy one-time franchise fee (no credits of their own).
 */
class FranchisePackagePurchase extends Model
{
    use HasUlid, SoftDeletes;

    protected $fillable = [
        'franchise_id', 'franchise_package_id', 'name', 'price', 'card_credits', 'is_fee',
        'purchased_on', 'note', 'created_by_id',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'card_credits' => 'integer',
            'is_fee' => 'boolean',
            'purchased_on' => 'date',
        ];
    }

    public function franchise(): BelongsTo
    {
        return $this->belongsTo(User::class, 'franchise_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(FranchisePackage::class, 'franchise_package_id');
    }
}
