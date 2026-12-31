<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\UserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Models\Role;
use App\Models\UserRole;
use App\Models\CsAssignment;
use App\Models\RoomPicHistory;
use App\Services\AuditLogService;
use App\Services\NotificationService;
use App\Traits\ApiResponse;
use App\Enums\SupervisorLevelEnum;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;

class UserController extends Controller
{
    use ApiResponse;

    /**
     * GET /users (admin)
     */
    public function index(Request $request)
    {
        $query = User::query()->with('roles');

        if ($request->has('search')) {
            $search = $request->get('search');
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                  ->orWhere('username', 'like', "%{$search}%")
                  ->orWhere('nip', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employment_type')) {
            $query->where('employment_type', $request->get('employment_type'));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->get('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $perPage = $request->get('per_page', 20);
        $users = $query->paginate($perPage);

        return $this->paginated(UserResource::collection($users), 'Daftar user berhasil diambil.');
    }

    /**
     * POST /users (admin)
     */
    public function store(UserRequest $request)
    {
        $data = $request->validated();

        if ($levelError = $this->validateSupervisorLevelChange($data, null, $request->user())) {
            return $levelError;
        }

        return DB::transaction(function () use ($data) {
            // 1. Buat User
            $user = User::create([
                'username' => $data['username'],
                'nip' => $data['nip'] ?? null,
                'email' => $data['email'],
                'password' => Hash::make($data['password'], ['rounds' => 12]),
                'full_name' => $data['full_name'],
                'phone' => $data['phone'] ?? null,
                'is_active' => isset($data['is_active']) ? (bool)$data['is_active'] : true,
                'employment_type' => $data['employment_type'] ?? 'tetap',
                'supervisor_level' => in_array('supervisor', $data['roles'], true) ? ($data['supervisor_level'] ?? null) : null,
            ]);

            // 2. Sync Roles (Manually insert to UserRole)
            $roles = Role::whereIn('name', $data['roles'])->get();
            foreach ($roles as $role) {
                UserRole::create([
                    'user_id' => $user->id,
                    'role_id' => $role->id,
                    'assigned_by' => Auth::id(),
                ]);
            }

            $user->load('roles');

            AuditLogService::log('CREATE_USER', 'users', $user->id, null, $user->toArray());

            // 3. Kirim welcome notification (In-app + email)
            NotificationService::send(
                $user->id,
                'WELCOME',
                'Selamat Datang di CAMS',
                "Halo {$user->full_name}, akun Anda di Cleaning Activity Monitoring System (CAMS) PT Widatra Bhakti telah berhasil dibuat.",
                [
                    'username' => $user->username,
                    'email' => $user->email,
                ],
                'both'
            );

            return $this->success(new UserResource($user), 'User berhasil dibuat.', 201);
        });
    }

    /**
     * GET /users/{id} (admin)
     */
    public function show($id)
    {
        $user = User::with(['roles', 'activeAssignment.shift', 'activeAssignment.building'])->findOrFail($id);
        return $this->success(new UserResource($user), 'Detail user berhasil diambil.');
    }

    /**
     * PATCH /users/{id} (admin)
     */
    public function update(UserRequest $request, $id)
    {
        $user = User::findOrFail($id);
        $actor = $request->user();

        if (!$this->canManageUser($actor, $user)) {
            return $this->error('Anda tidak memiliki wewenang untuk mengubah akun Supervisor tertinggi / Verifikator.', null, 403);
        }

        $oldData = $user->load('roles')->toArray();
        $data = $request->validated();

        if ($levelError = $this->validateSupervisorLevelChange($data, $user, $actor)) {
            return $levelError;
        }

        return DB::transaction(function () use ($user, $data, $oldData) {
            $updateData = [
                'username' => $data['username'],
                'email' => $data['email'],
                'full_name' => $data['full_name'],
                'phone' => $data['phone'] ?? null,
            ];

            if (array_key_exists('nip', $data)) {
                $updateData['nip'] = $data['nip'];
            }

            if (array_key_exists('employment_type', $data) && $data['employment_type'] !== null) {
                $updateData['employment_type'] = $data['employment_type'];
            }

            if (isset($data['is_active'])) {
                $updateData['is_active'] = (bool)$data['is_active'];
            }

            // Level hierarki: hanya berubah bila dikirim (validasi hak akses di atas); dibersihkan bila bukan supervisor
            if (array_key_exists('supervisor_level', $data)) {
                $updateData['supervisor_level'] = in_array('supervisor', $data['roles'], true) ? $data['supervisor_level'] : null;
            } elseif (!in_array('supervisor', $data['roles'], true)) {
                $updateData['supervisor_level'] = null;
            }

            if (!empty($data['password'])) {
                $updateData['password'] = Hash::make($data['password'], ['rounds' => 12]);
            }

            $user->update($updateData);

            // Sync Roles
            UserRole::where('user_id', $user->id)->delete();
            $roles = Role::whereIn('name', $data['roles'])->get();
            foreach ($roles as $role) {
                UserRole::create([
                    'user_id' => $user->id,
                    'role_id' => $role->id,
                    'assigned_by' => Auth::id(),
                ]);
            }

            $user->load('roles');

            AuditLogService::log('UPDATE_USER', 'users', $user->id, $oldData, $user->toArray());

            return $this->success(new UserResource($user), 'User berhasil diperbarui.');
        });
    }

    /**
     * PATCH /users/{id}/deactivate (admin)
     */
    public function deactivate($id)
    {
        $user = User::findOrFail($id);

        if (!$this->canManageUser(Auth::user(), $user)) {
            return $this->error('Anda tidak memiliki wewenang untuk menghapus akun Supervisor tertinggi / Verifikator.', null, 403);
        }

        // Proteksi Admin agar tidak bisa dihapus
        if ($user->hasRole('admin')) {
            return $this->error('Pengguna dengan peran Admin tidak dapat dihapus.', null, 400);
        }

        $oldData = $user->toArray();

        return DB::transaction(function () use ($user, $oldData) {
            // 1. Cabut semua Token Akses Sanctum
            $user->tokens()->delete();

            // 2. Nonaktifkan status akun
            $user->update(['is_active' => false]);

            // 3. Soft delete user (menjaga seluruh riwayat historis tugas, verifikasi, temuan, dll)
            $user->delete();

            // Catat log audit
            AuditLogService::log('DELETE_USER', 'users', $user->id, $oldData, null);

            return $this->success(null, 'Pengguna berhasil dinonaktifkan dan di-soft delete. Data historis tetap terjaga.');
        });
    }

    /**
     * DELETE /users/{id} (admin)
     */
    public function destroy($id)
    {
        return $this->deactivate($id);
    }

    /**
     * PATCH /users/{id}/toggle-status (admin, supervisor)
     * Mengubah status aktif / nonaktif pengguna secara instan
     */
    public function toggleStatus(Request $request, $id)
    {
        $user = User::findOrFail($id);
        $actor = Auth::user();

        // Proteksi 1: Jangan izinkan menonaktifkan diri sendiri
        if ($user->id === $actor->id) {
            return $this->error('Anda tidak dapat mengubah status aktif akun Anda sendiri.', null, 400);
        }

        // Proteksi 1b: akun Supervisor tertinggi / Verifikator hanya dapat dikelola Admin atau Supervisor tertinggi
        if (!$this->canManageUser($actor, $user)) {
            return $this->error('Anda tidak memiliki wewenang untuk mengubah status akun Supervisor tertinggi / Verifikator.', null, 403);
        }

        // Proteksi 2: Supervisor tidak boleh menonaktifkan akun Administrator
        if ($actor->hasRole('supervisor') && $user->hasRole('admin')) {
            return $this->error('Supervisor tidak memiliki wewenang untuk mengubah status akun Administrator.', null, 403);
        }

        $oldStatus = (bool)$user->is_active;
        $newStatus = !$oldStatus;

        $user->update(['is_active' => $newStatus]);

        // Jika dinonaktifkan, cabut semua token login aktif user tersebut
        if (!$newStatus) {
            $user->tokens()->delete();
        }

        AuditLogService::log('TOGGLE_USER_STATUS', 'users', $user->id, [
            'is_active' => $oldStatus
        ], [
            'is_active' => $newStatus
        ]);

        $statusText = $newStatus ? 'diaktifkan' : 'dinonaktifkan';
        return $this->success(new UserResource($user->load('roles')), "Status pengguna {$user->full_name} berhasil {$statusText}.");
    }

    /**
     * Ambil daftar staf aktif yang bisa di-assign tugas perbaikan (Admin/Supervisor).
     */
    public function assignableUsers(Request $request)
    {
        $users = User::where('is_active', true)
            ->whereHas('roles', function ($q) {
                $q->whereIn('name', ['cs']);
            })
            ->whereDoesntHave('roles', function ($q) {
                $q->whereIn('name', ['admin', 'supervisor']);
            })
            ->with(['roles', 'activeAssignment.shift', 'activeAssignment.building'])
            ->get();

        $sortedUsers = $users->sortByDesc(function ($user) {
            $assignment = $user->activeAssignment;
            if ($assignment && $assignment->shift) {
                return \App\Helpers\ShiftValidatorHelper::isWithinShift($assignment->shift) ? 2 : 1;
            }
            return 0;
        })->values();

        return $this->success(UserResource::collection($sortedUsers), 'Daftar staf aktif berhasil diambil.');
    }

    /**
     * Hanya Admin atau Supervisor tertinggi (Pak Winaryo) yang boleh memasang / mengubah level hierarki Supervisor.
     * Mengembalikan response error bila tidak sah / melanggar keunikan, atau null bila aman.
     */
    private function validateSupervisorLevelChange(array $data, ?User $target, User $actor)
    {
        if (!array_key_exists('supervisor_level', $data)) {
            return null;
        }

        $newLevel = $data['supervisor_level'] ?? null;
        $isSupervisor = in_array('supervisor', $data['roles'] ?? [], true);
        if (!$isSupervisor) {
            $newLevel = null; // level hanya bermakna untuk role supervisor
        }
        $oldLevel = $target?->supervisor_level;

        if ($newLevel === $oldLevel) {
            return null;
        }

        if (!$actor->hasRole('admin') && !$actor->isSupervisi4() && !$actor->isSupervisi2()) {
            return $this->error('Hanya Admin atau Supervisi tertinggi yang dapat mengatur level hierarki Supervisor.', null, 403);
        }

        if (in_array($newLevel, array_map(fn ($e) => $e->value, SupervisorLevelEnum::cases()), true)) {
            $holder = User::where('supervisor_level', $newLevel)
                ->where('is_active', true)
                ->when($target, fn ($q) => $q->where('id', '!=', $target->id))
                ->first();
            if ($holder) {
                return $this->error("Level tersebut sudah dipegang oleh {$holder->full_name}. Ubah level akun tersebut terlebih dahulu.", null, 422);
            }
        }

        return null;
    }

    /**
     * Akun hierarki Supervisi 1..4 hanya dapat dikelola Admin, Supervisi 4, atau dirinya sendiri.
     */
    private function canManageUser(User $actor, User $target): bool
    {
        if ($actor->id === $target->id || $actor->hasRole('admin') || $actor->isSupervisi4()) {
            return true;
        }
        return empty($target->supervisor_level);
    }
}
