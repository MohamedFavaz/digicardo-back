<?php

namespace App\Models;

use App\Traits\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Money a franchise paid the admin (towards its fee or per-card charges). */
class FranchisePayment extends Model
{
    use HasUlid, SoftDeletes;

    protected $fillable = ['franchise_id', 'amount', 'method', 'reference', 'note', 'paid_on', 'recorded_by_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date'];
    }
}
