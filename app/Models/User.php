<?php

namespace App\Models;

use App\Support\Money;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'phone', 'email', 'gender', 'dob', 'avatar', 'state', 'lga', 'nin', 'address', 'password', 'referral_code', 'settings', 'phone_verified_at'])]
#[Hidden(['password', 'remember_token', 'balance_kobo'])]
class User extends Authenticatable
{
    use HasFactory, Notifiable, HasApiTokens;

    // `balance` is a naira decimal string derived from balance_kobo, so the
    // API response shape is unchanged.
    protected $appends = ['balance'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'settings' => 'array',
            'balance_kobo' => 'integer',
            'points' => 'integer',
        ];
    }

    // balance_kobo and points are intentionally NOT in #[Fillable]: they may
    // only be changed by WalletService (and, later, the points ledger) so a
    // request payload can never touch them through mass assignment.
    protected function balance(): Attribute
    {
        return Attribute::get(fn () => Money::toNaira((int) $this->balance_kobo));
    }

    public function getLoginPreferenceAttribute(): string
    {
        return $this->settings['login_preference'] ?? 'remember_me';
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(UserTask::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(Deposit::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(AppNotification::class);
    }

    public function pushTokens(): HasMany
    {
        return $this->hasMany(PushToken::class);
    }

    public function cards(): HasMany
    {
        return $this->hasMany(UserCard::class);
    }

    protected static function booted(): void
    {
        static::deleting(function (User $user) {
            $user->tokens()->delete();
        });
    }
}
