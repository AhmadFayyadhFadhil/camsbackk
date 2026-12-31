<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use App\Enums\RoleEnum;
use App\Enums\SupervisorLevelEnum;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasApiTokens, HasUuids, SoftDeletes;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'username',
        'nip',
        'email',
        'password',
        'full_name',
        'phone',
        'foto_profile',
        'is_active',
        'last_login_at',
        'supervisor_level',
        'is_on_duty',
        'employment_type',
    ];

    protected $hidden = [
        'password',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_on_duty' => 'boolean',
        'last_login_at' => 'datetime',
    ];

    public function roles(): HasManyThrough
    {
        return $this->hasManyThrough(
            Role::class,
            UserRole::class,
            'user_id',     // Foreign key on user_roles
            'id',          // Foreign key on roles
            'id',          // Local key on users
            'role_id'      // Local key on user_roles
        );
    }

    public function hasRole(string|RoleEnum $role): bool
    {
        $roleName = $role instanceof RoleEnum ? $role->value : $role;
        return $this->roles()->where('name', $roleName)->exists();
    }

    /**
     * Level hierarki Supervisor (supervisi_1 | supervisi_2 | supervisi_3 | supervisi_4).
     * Null bila bukan supervisor / belum diatur.
     */
    public function supervisorLevel(): ?SupervisorLevelEnum
    {
        if (empty($this->supervisor_level) || !$this->hasRole(RoleEnum::SUPERVISOR)) {
            return null;
        }
        return SupervisorLevelEnum::tryFrom($this->supervisor_level);
    }

    /** Supervisi 1 (Kusnan Suhudi): Verifikator lapangan, wajib cek ke lokasi. */
    public function isSupervisi1(): bool
    {
        return $this->supervisorLevel() === SupervisorLevelEnum::SUPERVISI_1;
    }

    /** Supervisi 2 (Winaryo): Approver tahap 2 (dari ruangan) & backup saat S1 tidak bertugas. */
    public function isSupervisi2(): bool
    {
        return $this->supervisorLevel() === SupervisorLevelEnum::SUPERVISI_2;
    }

    /** Supervisi 3 (Denny Herlambang): Approver tahap 3 (dari ruangan). */
    public function isSupervisi3(): bool
    {
        return $this->supervisorLevel() === SupervisorLevelEnum::SUPERVISI_3;
    }

    /** Supervisi 4 (Melodi Bella Astria): Approver akhir / tertinggi (dari ruangan). */
    public function isSupervisi4(): bool
    {
        return $this->supervisorLevel() === SupervisorLevelEnum::SUPERVISI_4;
    }

    /** Alias kompatibilitas: Supervisi tertinggi (S4). */
    public function isHeadSupervisor(): bool
    {
        return $this->isSupervisi4();
    }

    /** Alias kompatibilitas: Supervisor Verifikator lapangan (S1). */
    public function isVerifierSupervisor(): bool
    {
        return $this->isSupervisi1();
    }

    /** OB Harian / tidak terikat jadwal shift tetap (mis. Nur Hidayat). */
    public function isDailyWorker(): bool
    {
        return $this->employment_type === 'harian';
    }

    public function userRoles(): HasMany
    {
        return $this->hasMany(UserRole::class, 'user_id');
    }

    public function csAssignments(): HasMany
    {
        return $this->hasMany(CsAssignment::class, 'cs_user_id');
    }

    public function activeAssignment(): HasOne
    {
        $today = today()->toDateString();
        return $this->hasOne(CsAssignment::class, 'cs_user_id')
            ->where('tanggal_mulai', '<=', $today)
            ->where(function ($query) use ($today) {
                $query->whereNull('tanggal_selesai')
                      ->orWhere('tanggal_selesai', '>=', $today);
            });
    }

    public function picHistories(): HasMany
    {
        return $this->hasMany(RoomPicHistory::class, 'user_id');
    }

    public function roomsAsPic(): HasMany
    {
        return $this->hasMany(Room::class, 'pic_user_id');
    }

    public function adhocTasksAssigned(): HasMany
    {
        return $this->hasMany(AdhocTask::class, 'cs_user_id');
    }

    public function adhocTasksCreated(): HasMany
    {
        return $this->hasMany(AdhocTask::class, 'created_by');
    }
}
