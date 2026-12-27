<?php

namespace App\Modules\Matching\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use App\Modules\Auth\Models\User;
use App\Modules\Profile\Models\Location;
use App\Modules\Profile\Models\Skill;

class ClientRequest extends Model
{
    protected $table = 'client_requests';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'client_id',
        'title',
        'description',
        'address_id',
        'detected_category',
        'status',
        'diagnostic_fee',
        'photos',
        'metadata',
    ];

    protected $casts = [
        'photos'         => 'array',
        'metadata'       => 'array',
        'diagnostic_fee' => 'decimal:2',
    ];

    protected static function booted()
    {
        static::creating(function ($model) {
            if (!$model->id) {
                $model->id = (string) Str::uuid();
            }
        });
    }

    public function client()
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function address()
    {
        return $this->belongsTo(Location::class, 'address_id');
    }

    public function category()
    {
        return $this->belongsTo(Skill::class, 'detected_category');
    }

    public function analysis()
    {
        return $this->hasOne(RequestAnalysis::class, 'request_id');
    }

    public function proposals()
    {
        return $this->hasMany(Proposal::class, 'request_id');
    }

    public function acceptedProposal()
    {
        return $this->hasOne(Proposal::class, 'request_id')->where('status', 'accepted');
    }

    public function matchingLogs()
    {
        return $this->hasMany(MatchingLog::class, 'request_id');
    }

    public function quotes()
    {
        return $this->hasMany(\App\Modules\Operations\Models\Quote::class, 'request_id');
    }

    /**
     * Règlement du devis accepté : `held` (fonds sous séquestre, à libérer), `unpaid` (rien n'est
     * bloqué) ou `paid` (technicien payé) ; nul tant qu'aucun devis n'est accepté.
     *
     * @return array{status: string, amount: float, invoice_id: string}|null
     */
    public function settlement(): ?array
    {
        $invoice = \App\Modules\Operations\Models\Invoice::whereHas('quote', fn ($q) => $q->where('request_id', $this->id))
            ->whereIn('status', ['unpaid', 'paid'])
            ->latest()
            ->first();
        if (!$invoice) {
            return null;
        }

        $status = $invoice->status;
        if ($status === 'unpaid' && \App\Modules\Finance\Models\Hold::where('reason', 'invoice:' . $invoice->id)->where('status', 'held')->exists()) {
            $status = 'held';
        }

        return ['status' => $status, 'amount' => (float) $invoice->amount, 'invoice_id' => $invoice->id];
    }

    /** Dernier devis transmis, avec l'éventuelle contre-proposition du client. */
    public function latestQuote(): ?array
    {
        $quote = $this->quotes()->whereIn('status', ['sent', 'countered', 'accepted', 'rejected'])
            ->latest('updated_at')->first();

        return $quote ? [
            'id'             => $quote->id,
            'status'         => $quote->status,
            'total_amount'   => (float) $quote->total_amount,
            'counter_amount' => $quote->counter_amount !== null ? (float) $quote->counter_amount : null,
        ] : null;
    }

    public function appointments()
    {
        return $this->hasMany(\App\Modules\Operations\Models\Appointment::class, 'request_id');
    }

    public function jobs()
    {
        return $this->hasMany(\App\Modules\Operations\Models\TechnicianJob::class, 'request_id');
    }
}
