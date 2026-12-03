<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AlertResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $expiresAt = $this->expires_at;

        return [
            'id' => $this->id,
            'target_price' => $this->target_price,
            'direction' => $this->direction->value,
            'expires_at' => $expiresAt?->format($expiresAt->micro === 0 ? 'Y-m-d\TH:i:sP' : 'Y-m-d\TH:i:s.uP'),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
