<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Traits\HasRoles;
use Laravel\Sanctum\HasApiTokens;




/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'name',
    'email',
    'company_id',
    'branch_id',
    'team_id',
    'phone',
    'employee_code',
    'hrms_id',
    'lead_work_type',
    'is_active',
    'password',
])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'profile_photo_path'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable, HasRoles, HasApiTokens;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1) . Str::substr($initials, -1)
            : $initials;
    }
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function canWorkOnLeads(string $type): bool
    {
        return $this->lead_work_type === null
            || $this->lead_work_type === $type
            || $this->hasRole('super_admin');
    }

    public static function leadWorkFilter(string $type, ?int $currentAssignee = null): \Closure
    {
        return fn ($query) => $query->whereNull('lead_work_type')
            ->orWhere('lead_work_type', $type)
            ->when(
                $currentAssignee !== null,
                fn ($users) => $users->orWhere('id', $currentAssignee)
            );
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
    public function team()
    {
        return $this->belongsTo(Team::class);
    }
    public function assignedLeads()
    {
        return $this->hasMany(Lead::class, 'assigned_to');
    }


    public function deviceTokens()
{
    return $this->hasMany(DeviceToken::class);
}




public function callingSetting()
{
    return $this->hasOne(CallingSetting::class);
}

public function callLogs()
{
    return $this->hasMany(CallLog::class);
}


}
