<?php

namespace App\Models;

use App\Traits\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Admin catalogue entry: a one-time package of card credits sold to franchises (e.g. ₹25,000 for 200 cards). */
class FranchisePackage extends Model
{
    use HasUlid, SoftDeletes;

    protected $fillable = ['name', 'price', 'card_credits', 'description', 'is_active'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'card_credits' => 'integer', 'is_active' => 'boolean'];
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(FranchisePackagePurchase::class);
    }
}
