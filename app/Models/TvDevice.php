<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TvDevice extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $hidden = ['secret_hash', 'auth_fingerprint'];
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'last_used_at' => 'datetime'];
    }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public static function eligible(User $user): bool
    {
        return in_array(mb_strtolower(trim($user->role?->nombre ?? '')), ['cocinero', 'cocina', 'parrilla'], true);
    }
    public static function fingerprint(User $user): string
    {
        return hash('sha256', implode('|', [$user->getAuthPassword(), $user->pin, $user->role_id, $user->estacion_id]));
    }
    public function permits(User $user): bool
    {
        return (int)$this->user_id === (int)$user->id && !$this->revoked_at && $this->expires_at->isFuture()
            && self::eligible($user) && hash_equals($this->auth_fingerprint, self::fingerprint($user));
    }
}
