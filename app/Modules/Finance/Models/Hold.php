<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Hold extends Model
{
    use HasFactory;

    protected $table = 'holds';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;

    protected $fillable = [
        'wallet_id', 'amount', 'reason',
        'status', 'released_at', 'related_payment',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'created_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    protected static function booted()
    {
        static::creating(function ($model) {
            if (!$model->id) {
                $model->id = (string) Str::uuid();
            }
        });
    }

    public function wallet()
    {
        return $this->belongsTo(Wallet::class);
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class, 'related_payment');
    }

    /** Facture garantie par ce séquestre (motif `invoice:{id}`), s'il y en a une. */
    public function invoice(): ?\App\Modules\Operations\Models\Invoice
    {
        $id = \Illuminate\Support\Str::after((string) $this->reason, 'invoice:');

        return str_starts_with((string) $this->reason, 'invoice:') && \Illuminate\Support\Str::isUuid($id)
            ? \App\Modules\Operations\Models\Invoice::with('quote')->find($id)
            : null;
    }
}
