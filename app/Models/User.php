<?php

namespace App\Models;

use Illuminate\Support\Facades\Hash;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements \Illuminate\Contracts\Translation\HasLocalePreference
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'users';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'username',
        'password',
        'ai_enabled',
        'ai_mode',
        'ai_model',
        'ai_temperature',
        'ai_max_tokens',
        'ai_system_prompt',
        'ai_business_hours_only',
        'locale',
        'chat_signature',
    ];


    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'active'
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'ai_enabled' => 'boolean',
        'ai_temperature' => 'decimal:2',
        'ai_max_tokens' => 'integer',
        'ai_business_hours_only' => 'boolean',
    ];

    /**
     * Transient accessor: resolves the active WhatsApp instance for legacy `$user->phone` usage.
     */
    public function getInstanceActive()
    {
        // First connected instance (randomized when several exist)
        $activeInstance = $this->instances()
            ->where('status', 'connected')
            ->inRandomOrder()
            ->first();

        // Return the model or null so callers can null-check safely
        return $activeInstance ? $activeInstance : null;
    }


    /**
     * Always encrypt password when it is updated.
     *
     * @param $value
     * @return string
     */
    public function setPasswordAttribute($value)
    {
        // several controllers already pass Hash::make(...): hashing a hash again made every changed password impossible to log in with
        $this->attributes['password'] = is_string($value) && strlen($value) === 60 && Hash::info($value)['algoName'] === 'bcrypt' ? $value : bcrypt($value);
        return $this;
    }


    /**
     * Check if user is active
     *
     * @return bool
     */
    public function isActive()
    {
        return $this->active;
    }

    /** Works for another account (sub-user). */
    public function isMember(): bool
    {
        return $this->parent_user_id !== null;
    }

    public function members()
    {
        return $this->hasMany(User::class, 'parent_user_id');
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'parent_user_id');
    }

    public function isAdmin()
    {
        return $this->role === 'admin';
    }

    public function pushSubscriptions()
    {
        return $this->hasMany(PushSubscription::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function instances()
    {
        return $this->hasMany('App\Models\Instance', 'user_id', 'id');
    }

    public function aiSessions()
    {
        return $this->hasMany('App\Models\AiSession', 'user_id', 'id');
    }

    public function aiRules()
    {
        return $this->hasMany('App\Models\AiRule', 'user_id', 'id');
    }

    /** E-mails and notifications (also when sent from a queue worker) use the language the person picked. */
    public function preferredLocale()
    {
        return $this->locale ?: config('languages.default');
    }

    /** Used by Laravel's password broker: the link goes out in the user's own language. */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new \App\Notifications\ResetPasswordLink($token));
    }
}
