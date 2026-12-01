<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class RememberedDeviceToken extends Model
{
    private const TTL_DAYS = 30;

    protected $fillable = [
        'user_id',
        'token_hash',
        'user_agent',
        'last_used_at',
        'expires_at',
        'revoked_at',
    ];

    protected $casts = [
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function issueForUser(User $user, ?string $userAgent = null): string
    {
        $raw = bin2hex(random_bytes(32));

        self::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $raw),
            'user_agent' => $userAgent ? mb_substr($userAgent, 0, 512) : null,
            'last_used_at' => now(),
            'expires_at' => now()->addDays(self::TTL_DAYS),
        ]);

        return $raw;
    }

    /**
     * Validates a remembered device token for the given user and rotates it
     * atomically (single-use rotation). Returns the new raw token, or null
     * if missing, expired, or revoked.
     */
    public static function rotateForUser(int $userId, string $rawToken): ?string
    {
        $hash = hash('sha256', $rawToken);
        $newRaw = bin2hex(random_bytes(32));

        $updated = DB::transaction(function () use ($userId, $hash, $newRaw) {
            $record = self::query()
                ->where('user_id', $userId)
                ->where('token_hash', $hash)
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (! $record) {
                return false;
            }

            $record->forceFill([
                'token_hash' => hash('sha256', $newRaw),
                'last_used_at' => now(),
                'expires_at' => now()->addDays(self::TTL_DAYS),
            ])->save();

            return true;
        });

        return $updated ? $newRaw : null;
    }

    public static function revokeToken(int $userId, string $rawToken): void
    {
        self::query()
            ->where('user_id', $userId)
            ->where('token_hash', hash('sha256', $rawToken))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    public static function revokeAllForUser(int $userId): void
    {
        self::query()
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }
}
