<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Deposit extends Model
{
    protected $fillable = [
        'user_id',
        'payment_method_id',
        'amount',
        'converted_amount',
        'fee_percent',
        'fee_amount',
        'total_amount',
        'exchange_rate',
        'transaction_reference',
        'transaction_hash',
        'payment_proof',
        'expires_at',
        'currency',
        'structured_data',
        'auto_res_dump',
        'status',
    ];


    public function postingReference(): string
    {
        return 'deposit:'.$this->id;
    }

    public static function decimalPlaces(): int
    {
        $scale = filter_var(getSetting('decimal_places', 2), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 8],
        ]);

        return $scale === false ? 2 : $scale;
    }

    protected function casts(): array
    {
        $decimal_places = self::decimalPlaces();
        return [
            'amount' => 'decimal:' . $decimal_places,
            // 'converted_amount' =>  //
            'fee_percent' => 'decimal:' . $decimal_places,
            'fee_amount' => 'decimal:' . $decimal_places,
            'total_amount' => 'decimal:' . $decimal_places,
            'exchange_rate' => 'decimal:' . $decimal_places,
            'expires_at' => 'integer',
        ];
    }

    //define the relationship with the user
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // define relationship to the payment method
    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);

    }


    // failed scope
    public function scopeFailed($query)
    {
        return $query->where('status', 'failed');
    }


    // pending scope
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    // completed scope
    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    // successful scope (alias for completed)
    public function scopeSuccessful($query)
    {
        return $this->scopeCompleted($query);
    }

    // rejected scope (alias for failed)
    public function scopeRejected($query)
    {
        return $this->scopeFailed($query);
    }


}
