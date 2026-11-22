<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An old card address that now forwards to the card's current username. */
class UsernameRedirect extends Model
{
    use HasUlids;

    protected $fillable = ['old_username', 'profile_id'];

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }
}
