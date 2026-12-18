<?php

namespace App\Models;

use Database\Factories\DeviceTokenFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One place a person gets push notifications: an Android app (a Firebase token) or a browser (a Web Push endpoint).
 */
#[Fillable(['user_id', 'platform', 'token', 'token_hash', 'keys', 'label', 'last_used_at'])]
class DeviceToken extends Model
{
    /** @use HasFactory<DeviceTokenFactory> */
    use HasFactory;

    public const PLATFORMS = ['android', 'web'];

    protected function casts(): array
    {
        return [
            'keys' => 'array',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function hashFor(string $token): string
    {
        return hash('sha256', $token);
    }
}
