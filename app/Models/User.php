<?php

namespace App\Models;

use App\Notifications\ResetPasswordNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    public const PENDING_COUNT_CACHE_KEY = 'drc_pending_user_count';

    public const ROLE_PPIC           = 'PPIC';
    public const ROLE_STAFF_MATERIAL = 'STAFF_MATERIAL';
    public const ROLE_STAFF_FG       = 'STAFF_FG';
    public const ROLE_STAFF_QC       = 'STAFF_QC';

    public const ROLES = [
        self::ROLE_PPIC,
        self::ROLE_STAFF_MATERIAL,
        self::ROLE_STAFF_FG,
        self::ROLE_STAFF_QC,
    ];

    public const STAFF_ROLES = [
        self::ROLE_STAFF_MATERIAL,
        self::ROLE_STAFF_FG,
        self::ROLE_STAFF_QC,
    ];

    public const STATUS_PENDING  = 'PENDING';
    public const STATUS_ACTIVE   = 'ACTIVE';
    public const STATUS_INACTIVE = 'INACTIVE';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACTIVE,
        self::STATUS_INACTIVE,
    ];

    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'role',
        'status',
        'requested_role',
        'approved_by',
        'approved_at',
        'email_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected static function booted(): void
    {
        static::saved(function () {
            Cache::forget(self::PENDING_COUNT_CACHE_KEY);
        });

        static::deleted(function () {
            Cache::forget(self::PENDING_COUNT_CACHE_KEY);
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'approved_at'       => 'datetime',
            'password'          => 'hashed',
        ];
    }

    public function sendPasswordResetNotification($token): void
    {
        ResetPasswordNotification::configureMailView();

        $this->notify(new ResetPassword($token));
    }

    public function approvedBy()
    {
        return $this->belongsTo(self::class, 'approved_by');
    }

    public function isPpic(): bool
    {
        return $this->role === self::ROLE_PPIC;
    }

    public function isStaffMaterial(): bool
    {
        return $this->role === self::ROLE_STAFF_MATERIAL;
    }

    public function isStaffFg(): bool
    {
        return $this->role === self::ROLE_STAFF_FG;
    }

    public function isStaffQc(): bool
    {
        return $this->role === self::ROLE_STAFF_QC;
    }

    public function isStaff(): bool
    {
        return in_array($this->role, self::STAFF_ROLES, true);
    }

    public function isActive(): bool
    {
        return ($this->status ?? self::STATUS_ACTIVE) === self::STATUS_ACTIVE;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isInactive(): bool
    {
        return $this->status === self::STATUS_INACTIVE;
    }

    public function homeRouteName(): string
    {
        return $this->isPpic() ? 'dashboard' : 'scanner.portal';
    }

    public function getRoleLabelAttribute(): string
    {
        return match ($this->role) {
            self::ROLE_PPIC           => 'PPIC',
            self::ROLE_STAFF_MATERIAL => 'Staff Material',
            self::ROLE_STAFF_FG       => 'Staff FG',
            self::ROLE_STAFF_QC       => 'Staff QC',
            default                   => (string) $this->role,
        };
    }
}