<?php

namespace App\Models;

use App\Enums\AlertDirection;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Alert extends Model
{
    protected $fillable = ['user_id', 'target_price', 'direction', 'expires_at'];

    protected $casts = [
        'target_price' => 'integer',
        'direction' => AlertDirection::class,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function expiresAt(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null ? null : CarbonImmutable::parse($value, 'UTC'),
            set: fn (DateTimeInterface|string|null $value) => $value === null
                ? null
                : self::formatExpiry(CarbonImmutable::parse($value)),
        )->withoutObjectCaching();
    }

    public static function formatExpiry(CarbonImmutable $expiry): string
    {
        return $expiry->utc()->format('Y-m-d H:i:s.u');
    }
}
