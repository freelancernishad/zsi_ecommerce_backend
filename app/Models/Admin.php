<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Tymon\JWTAuth\Contracts\JWTSubject;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Auth\Passwords\CanResetPassword;

class Admin extends Authenticatable implements JWTSubject, MustVerifyEmail
{
    use HasFactory, Notifiable, CanResetPassword;

    protected $fillable = [
        'name',
        'email',
        'password',
        'username',
        'role',
        'otp',
        'otp_expires_at',
        'email_verification_hash',
        'email_verification_sent_at',
    ];

    /** Emails are case-insensitive identifiers: store one canonical form
     *  so case-variant duplicates/logins cannot split an account. */
    public function setEmailAttribute($value): void
    {
        $this->attributes['email'] = $value === null ? null : strtolower(trim((string) $value));
    }

    protected $hidden = [
        'password',
        'remember_token',
        'email_verified_at',
        'otp',
        'otp_expires_at',
        'email_verification_hash',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'otp_expires_at' => 'datetime',
        'email_verification_sent_at' => 'datetime',
            'password_changed_at' => 'datetime',
        'password' => 'hashed',
    ];

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'username' => $this->username,
            'role' => $this->roleName(),
            'email_verified' => !is_null($this->email_verified_at),
            "guard" => "admin",
            "model" => Admin::class
        ];
    }

    /** An account without a role gets the lowest rights. */
    public function roleName(): string
    {
        return $this->role ?: 'cashier';
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->roleName(), $roles, true);
    }
}
