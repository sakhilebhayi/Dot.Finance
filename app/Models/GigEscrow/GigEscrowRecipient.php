<?php

namespace App\Models\GigEscrow;

use Illuminate\Database\Eloquent\Model;

/** An earner's Paystack transfer recipient (R-76). Never holds the account number: only Paystack's code, last4, bank code and a keyed fingerprint. */
class GigEscrowRecipient extends Model
{
    protected $guarded = [];

    protected $hidden = ['account_fingerprint'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
