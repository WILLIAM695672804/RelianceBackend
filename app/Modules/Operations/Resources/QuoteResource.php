<?php

namespace App\Modules\Operations\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class QuoteResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'           => $this->id,
            'request_id'   => $this->request_id,
            'issuer_id'    => $this->issuer_id,
            'issuer'       => $this->whenLoaded('issuer', fn () => [
                'id'   => $this->issuer->id,
                'name' => $this->issuer->name,
                'avatar_url' => $this->issuer->avatar_url,
            ]),
            'total_amount' => $this->total_amount,
            // Contre-proposition du client, tant que le technicien n'y a pas répondu.
            'counter_amount'  => $this->counter_amount,
            'counter_message' => $this->counter_message,
            'breakdown'    => $this->breakdown,
            'status'       => $this->status,
            'valid_until'  => $this->valid_until?->toDateString(),
            'created_at'   => $this->created_at?->toISOString(),
            'updated_at'   => $this->updated_at?->toISOString(),
        ];
    }
}
