<?php

namespace App\Models;

use App\Traits\HasUlid;
use Illuminate\Database\Eloquent\Model;

/** A franchise's own card plan and the price it sells it to customers for (franchise money only). */
class FranchiseCardPlan extends Model
{
    use HasUlid;

    protected $fillable = ['franchise_id', 'name', 'price', 'months', 'description', 'is_active'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'months' => 'integer', 'is_active' => 'boolean'];
    }
}
