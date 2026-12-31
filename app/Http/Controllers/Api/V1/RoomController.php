<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\RoomRequest;
use App\Http\Resources\RoomResource;
use App\Models\Room;
use App\Models\User;
use App\Models\RoomPicHistory;
use App\Services\QrCodeService;
use App\Services\AuditLogService;
use App\Traits\ApiResponse;
use App\Enums\RoleEnum;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

class RoomController extends Controller
{
    use ApiResponse;

    protected QrCodeService $qrCodeService;

    public function __construct(QrCodeService $qrCodeService)
    {
        $this->qrCodeService = $qrCodeService;
    }

    /**
     * GET /rooms (admin, supervisor)
     */
    public function index(Request $request)
    {
        // Join ke room_areas hanya untuk pengurutan/pencarian per area (urutan sesuai sumber data Excel).
        $query = Room::query()
            ->select('rooms.*')
            ->leftJoin('room_areas', 'room_areas.id', '=', 'rooms.room_area_id')
            ->whereHas('building')
            ->with(['building.shifts', 'pic', 'template', 'assets', 'area']);

        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where(function ($q) use ($search) {
                $q->where('rooms.nama_ruangan', 'like', "%{$search}%")
                  ->orWhere('rooms.kode_ruangan', 'like', "%{$search}%")
                  ->orWhere('room_areas.nama_area', 'like', "%{$search}%");
            });
        }

        if ($request->filled('room_area_id')) {
            $areaFilter = $request->get('room_area_id');
            if ($areaFilter === 'none') {
                $query->whereNull('rooms.room_area_id');
            } else {
                $query->where('rooms.room_area_id', $areaFilter);
            }
        }

        if ($request->has('is_active')) {
            $query->where('rooms.is_active', filter_var($request->get('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        // Urutan: area (sesuai Excel) -> urutan ruangan dalam area -> nama. Ruangan tanpa area di paling bawah.
        $query->orderByRaw('room_areas.urutan IS NULL')
              ->orderBy('room_areas.urutan')
              ->orderByRaw('rooms.urutan_area IS NULL')
              ->orderBy('rooms.urutan_area')
              ->orderBy('rooms.nama_ruangan');

        $perPage = $request->get('per_page', 20);
        $rooms = $query->paginate($perPage);

        return $this->paginated(RoomResource::collection($rooms), 'Daftar ruangan berhasil diambil.');
    }

    /**
     * POST /rooms (admin)
     */
    public function store(RoomRequest $request)
    {
        $data = $request->validated();

        // Validasi PIC jika diisi
        if (!empty($data['pic_user_id'])) {
            $picUser = User::findOrFail($data['pic_user_id']);
            if (!$picUser->hasRole(RoleEnum::PIC)) {
                return $this->error('Validasi gagal.', ['pic_user_id' => ['User yang dipilih harus memiliki peran PIC.']], 422);
            }
        }

        return DB::transaction(function () use ($data) {
            $roomId = (string) Str::uuid();
            $token = (string) Str::uuid();

            // 1. Generate QR Code
            $qrBinary = $this->qrCodeService->generate($roomId, $token, $data['building_id'], $data['kode_ruangan'], $data['nama_ruangan']);

            // 2. Create Room
            $room = Room::create([
                'id' => $roomId,
                'building_id' => $data['building_id'],
                'room_area_id' => $data['room_area_id'] ?? null,
                'kode_ruangan' => $data['kode_ruangan'],
                'nama_ruangan' => $data['nama_ruangan'],
                'lantai' => $data['lantai'] ?? null,
                'pic_user_id' => $data['pic_user_id'] ?? null,
                'checklist_template_id' => $data['checklist_template_id'] ?? null,
                'latitude' => isset($data['latitude']) && $data['latitude'] !== '' ? $data['latitude'] : null,
                'longitude' => isset($data['longitude']) && $data['longitude'] !== '' ? $data['longitude'] : null,
                'radius_meter' => isset($data['radius_meter']) && $data['radius_meter'] !== '' ? (int)$data['radius_meter'] : null,
                'qr_code_token' => $token,
                'qr_code_image' => $qrBinary,
                'is_active' => true,
            ]);

            // 3. Create PIC History jika PIC diisi
            if (!empty($data['pic_user_id'])) {
                RoomPicHistory::create([
                    'room_id' => $room->id,
                    'user_id' => $data['pic_user_id'],
                    'tanggal_mulai' => today(),
                ]);
            }

            $room->load(['building', 'pic', 'template', 'area']);

            AuditLogService::log('ROOM_CREATED', 'rooms', $room->id, null, $room->toArray());

            return $this->success(new RoomResource($room), 'Ruangan berhasil dibuat.', 201);
        });
    }

    /**
     * GET /rooms/{id} (admin, supervisor, pic)
     */
    public function show($id)
    {
        $room = Room::with(['building', 'pic', 'template', 'assets', 'area'])->findOrFail($id);
        return $this->success(new RoomResource($room), 'Detail ruangan berhasil diambil.');
    }

    /**
     * PATCH /rooms/{id} (admin)
     */
    public function update(RoomRequest $request, $id)
    {
        $room = Room::findOrFail($id);
        $oldData = $room->toArray();
        $data = $request->validated();

        // Validasi PIC jika diisi
        if (!empty($data['pic_user_id'])) {
            $picUser = User::findOrFail($data['pic_user_id']);
            if (!$picUser->hasRole(RoleEnum::PIC)) {
                return $this->error('Validasi gagal.', ['pic_user_id' => ['User yang dipilih harus memiliki peran PIC.']], 422);
            }
        }

        return DB::transaction(function () use ($room, $data, $oldData) {
            // Jika area dipindah, urutan lama tidak berlaku lagi (ruangan diurutkan menurut nama di area barunya).
            $newAreaId = array_key_exists('room_area_id', $data) ? ($data['room_area_id'] ?: null) : $room->room_area_id;
            $areaChanged = $newAreaId !== $room->room_area_id;

            $room->update([
                'building_id' => $data['building_id'],
                'room_area_id' => $newAreaId,
                'urutan_area' => $areaChanged ? null : $room->urutan_area,
                'kode_ruangan' => $data['kode_ruangan'],
                'nama_ruangan' => $data['nama_ruangan'],
                'lantai' => $data['lantai'] ?? null,
                'checklist_template_id' => $data['checklist_template_id'] ?? null,
                'latitude' => array_key_exists('latitude', $data) ? ($data['latitude'] !== '' && $data['latitude'] !== null ? $data['latitude'] : null) : $room->latitude,
                'longitude' => array_key_exists('longitude', $data) ? ($data['longitude'] !== '' && $data['longitude'] !== null ? $data['longitude'] : null) : $room->longitude,
                'radius_meter' => array_key_exists('radius_meter', $data) ? ($data['radius_meter'] !== '' && $data['radius_meter'] !== null ? (int)$data['radius_meter'] : null) : $room->radius_meter,
            ]);

            // Tangani pergantian PIC
            $newPicId = $data['pic_user_id'] ?? null;
            if ($room->pic_user_id !== $newPicId) {
                // Akhiri PIC sebelumnya
                if ($room->pic_user_id) {
                    RoomPicHistory::where('room_id', $room->id)
                        ->where('user_id', $room->pic_user_id)
                        ->whereNull('tanggal_selesai')
                        ->update(['tanggal_selesai' => today()->subDay()]);
                }

                // Tambah PIC baru
                if ($newPicId) {
                    RoomPicHistory::create([
                        'room_id' => $room->id,
                        'user_id' => $newPicId,
                        'tanggal_mulai' => today(),
                    ]);
                }

                $room->update(['pic_user_id' => $newPicId]);
            }

            $room->load(['building', 'pic', 'template', 'area']);

            AuditLogService::log('UPDATE_ROOM', 'rooms', $room->id, $oldData, $room->toArray());

            return $this->success(new RoomResource($room), 'Ruangan berhasil diperbarui.');
        });
    }

    /**
     * PATCH /rooms/{id}/pic (admin)
     */
    public function updatePic(Request $request, $id)
    {
        $request->validate([
            'pic_user_id' => ['required', 'uuid', 'exists:users,id']
        ]);

        $room = Room::findOrFail($id);
        $newPicId = $request->pic_user_id;

        // Validasi PIC
        $picUser = User::findOrFail($newPicId);
        if (!$picUser->hasRole(RoleEnum::PIC)) {
            return $this->error('Validasi gagal.', ['pic_user_id' => ['User yang dipilih harus memiliki peran PIC.']], 422);
        }

        if ($room->pic_user_id === $newPicId) {
            return $this->success(new RoomResource($room->load(['building', 'pic'])), 'PIC ruangan tidak berubah.');
        }

        $oldData = $room->toArray();

        return DB::transaction(function () use ($room, $newPicId, $oldData) {
            // Akhiri PIC sebelumnya
            if ($room->pic_user_id) {
                RoomPicHistory::where('room_id', $room->id)
                    ->where('user_id', $room->pic_user_id)
                    ->whereNull('tanggal_selesai')
                    ->update(['tanggal_selesai' => today()->subDay()]);
            }

            // Tambah PIC baru
            RoomPicHistory::create([
                'room_id' => $room->id,
                'user_id' => $newPicId,
                'tanggal_mulai' => today(),
            ]);

            $room->update(['pic_user_id' => $newPicId]);
            $room->load(['building', 'pic']);

            AuditLogService::log('ROOM_PIC_UPDATED', 'rooms', $room->id, $oldData, $room->toArray());

            return $this->success(new RoomResource($room), 'PIC ruangan berhasil diperbarui.');
        });
    }

    /**
     * PATCH /rooms/{id}/deactivate (admin)
     */
    public function deactivate($id)
    {
        $room = Room::findOrFail($id);
        $oldData = $room->toArray();

        $room->update(['is_active' => false]);

        AuditLogService::log('ROOM_DEACTIVATED', 'rooms', $room->id, $oldData, $room->toArray());

        return $this->success(new RoomResource($room->load(['building', 'pic'])), 'Ruangan berhasil dinonaktifkan.');
    }

    /**
     * GET /rooms/{id}/pic-history (admin, supervisor)
     */
    public function picHistory($id)
    {
        $room = Room::findOrFail($id);
        $history = RoomPicHistory::where('room_id', $room->id)
            ->with('user')
            ->orderBy('tanggal_mulai', 'desc')
            ->get()
            ->map(fn($item) => [
                'id' => $item->id,
                'user_id' => $item->user_id,
                'full_name' => $item->user?->full_name,
                'username' => $item->user?->username,
                'tanggal_mulai' => $item->tanggal_mulai?->toDateString(),
                'tanggal_selesai' => $item->tanggal_selesai?->toDateString(),
            ]);

        return $this->success($history, 'History pergantian PIC berhasil diambil.');
    }

    /**
     * POST /rooms/{id}/qr-code/regenerate (admin)
     */
    public function regenerateQrCode($id)
    {
        $room = Room::findOrFail($id);
        $oldData = $room->toArray();

        $token = (string) Str::uuid();
        $qrBinary = $this->qrCodeService->generate($room->id, $token, $room->building_id, $room->kode_ruangan, $room->nama_ruangan);

        $room->update([
            'qr_code_token' => $token,
            'qr_code_image' => $qrBinary,
        ]);

        AuditLogService::log('ROOM_QR_REGENERATED', 'rooms', $room->id, $oldData, $room->toArray());

        return $this->success(new RoomResource($room->load(['building', 'pic'])), 'QR Code ruangan berhasil di-regenerate.');
    }

    /**
     * GET /rooms/{id}/qr-code/download (admin)
     */
    public function downloadQrCode($id)
    {
        $room = Room::findOrFail($id);

        if (!$room->qr_code_image) {
            $token = $room->qr_code_token ?: (string) Str::uuid();
            $qrBinary = $this->qrCodeService->generate($room->id, $token, $room->building_id, $room->kode_ruangan, $room->nama_ruangan);
            $room->update([
                'qr_code_token' => $token,
                'qr_code_image' => $qrBinary,
            ]);
            $room->refresh();
        }

        // Streaming binary PNG langsung dari DB ke browser
        return response($room->qr_code_image, 200)
            ->header('Content-Type', 'image/png')
            ->header('Content-Disposition', 'attachment; filename="QR_' . $room->kode_ruangan . '.png"');
    }

    /**
     * DELETE /rooms/{id} (admin, supervisor)
     */
    public function destroy($id)
    {
        $room = Room::findOrFail($id);
        $oldData = $room->toArray();

        return DB::transaction(function () use ($room, $oldData) {
            // 1. Bersihkan tugas, submission, hasil checklist terkait ruangan ini
            $taskIds = \App\Models\Task::where('room_id', $room->id)->pluck('id');
            if ($taskIds->isNotEmpty()) {
                $subIds = \App\Models\ChecklistSubmission::whereIn('task_id', $taskIds)->pluck('id');
                if ($subIds->isNotEmpty()) {
                    DB::table('verifications')->whereIn('submission_id', $subIds)->delete();
                    DB::table('submission_materials')->whereIn('submission_id', $subIds)->delete();
                    \App\Models\ChecklistResult::whereIn('submission_id', $subIds)->delete();
                    \App\Models\ChecklistSubmission::whereIn('id', $subIds)->delete();
                }
                \App\Models\Task::whereIn('id', $taskIds)->delete();
            }

            // 2. Bersihkan seluruh jadwal pada ruangan ini
            \App\Models\Schedule::where('room_id', $room->id)->delete();

            // 3. Bersihkan riwayat audit aset ruangan ini
            $auditIds = \App\Models\RoomAssetAudit::where('room_id', $room->id)->pluck('id');
            if ($auditIds->isNotEmpty()) {
                DB::table('room_asset_audit_items')->whereIn('room_asset_audit_id', $auditIds)->delete();
                \App\Models\RoomAssetAudit::whereIn('id', $auditIds)->delete();
            }

            // 4. Bersihkan aset ruangan
            \App\Models\RoomAsset::where('room_id', $room->id)->delete();

            // 5. Deaktivasi dan soft delete ruangan
            $room->update(['is_active' => false]);
            $room->delete();

            // Catat log audit
            AuditLogService::log('DELETE_ROOM', 'rooms', $room->id, $oldData, null);

            return $this->success(null, 'Ruangan dan seluruh data terkait berhasil dihapus sepenuhnya.');
        });
    }

    /**
     * GET /rooms/{id}/checklists (admin, supervisor)
     * Menampilkan item bawaan Template Checklist vs item tambahan khusus ruangan ini.
     */
    public function checklists($id)
    {
        $room = Room::with(['template.items'])->findOrFail($id);

        $templateItems = ($room->template?->items ?? collect())->map(fn ($item) => [
            'id' => $item->id,
            'nama_item' => $item->nama_item,
            'frekuensi' => $item->frekuensi ?: 'harian',
            'hari_minggu' => $item->hari_minggu,
            'tanggal_bulan' => $item->tanggal_bulan,
        ])->values();

        $templateNamesLower = $templateItems
            ->map(fn ($item) => mb_strtolower(trim($item['nama_item'])))
            ->toArray();

        $schedules = \App\Models\Schedule::with(['checklistItem', 'shift'])
            ->where('room_id', $room->id)
            ->where('is_active', true)
            ->get();

        $customItems = $schedules
            ->filter(function ($sch) use ($templateNamesLower) {
                $name = $sch->checklistItem?->nama_item;
                return $name && !in_array(mb_strtolower(trim($name)), $templateNamesLower, true);
            })
            ->groupBy('checklist_item_id')
            ->map(function ($group) {
                $first = $group->first();
                $item = $first->checklistItem;
                return [
                    'checklist_item_id' => $item->id,
                    'nama_item' => $item->nama_item,
                    'kategori' => $item->kategori,
                    'frekuensi' => $first->frekuensi instanceof \BackedEnum ? $first->frekuensi->value : (string) $first->frekuensi,
                    'hari_minggu' => $first->hari_minggu,
                    'tanggal_bulan' => $first->tanggal_bulan,
                    'shift_codes' => $group->map(fn ($s) => $s->shift?->kode_shift)->filter()->unique()->values(),
                ];
            })
            ->values();

        return $this->success([
            'room_id' => $room->id,
            'template_name' => $room->template?->nama_template,
            'template_items' => $templateItems,
            'custom_items' => $customItems,
        ], 'Daftar checklist ruangan berhasil diambil.');
    }

    /**
     * POST /rooms/{id}/custom-checklists (admin, supervisor)
     * Tambah item checklist tambahan khusus untuk ruangan ini ke semua shift aktif gedung.
     */
    public function storeCustomChecklist(Request $request, $id)
    {
        $room = Room::with('building.shifts')->findOrFail($id);

        $data = $request->validate([
            'nama_item' => ['required', 'string', 'max:255'],
            'frekuensi' => ['nullable', 'string', 'in:harian,mingguan,bulanan'],
            'hari_minggu' => ['nullable', 'integer', 'between:0,6'],
            'tanggal_bulan' => ['nullable', 'integer', 'between:1,31'],
        ]);

        $namaItem = trim($data['nama_item']);
        $freqValue = $data['frekuensi'] ?? 'harian';
        $freqEnum = \App\Enums\FrequencyEnum::from($freqValue);

        $shifts = $room->building?->shifts?->where('is_active', true) ?? collect();
        if ($shifts->isEmpty()) {
            $shifts = \App\Models\Shift::where('is_active', true)->get();
        }
        if ($shifts->isEmpty()) {
            return $this->error('Belum ada shift aktif yang terhubung dengan gedung ruangan ini.', [], 422);
        }

        return DB::transaction(function () use ($room, $namaItem, $freqEnum, $data, $shifts) {
            $item = \App\Models\ChecklistItem::whereRaw('LOWER(TRIM(nama_item)) = ?', [mb_strtolower($namaItem)])->first();
            if (!$item) {
                $item = \App\Models\ChecklistItem::create([
                    'nama_item' => $namaItem,
                    'kategori' => 'Khusus Ruangan',
                    'is_active' => true,
                    'created_by' => auth()->id(),
                ]);
            }

            $maxOrder = (int) \App\Models\Schedule::where('room_id', $room->id)->max('urutan');

            foreach ($shifts as $shift) {
                \App\Models\Schedule::updateOrCreate(
                    [
                        'room_id' => $room->id,
                        'checklist_item_id' => $item->id,
                        'shift_id' => $shift->id,
                    ],
                    [
                        'frekuensi' => $freqEnum,
                        'hari_minggu' => $freqEnum === \App\Enums\FrequencyEnum::MINGGUAN ? ($data['hari_minggu'] ?? 1) : null,
                        'tanggal_bulan' => $freqEnum === \App\Enums\FrequencyEnum::BULANAN ? ($data['tanggal_bulan'] ?? 1) : null,
                        'target_jam_mulai' => $shift->jam_mulai,
                        'target_jam_selesai' => $shift->jam_selesai,
                        'estimasi_durasi_menit' => 15,
                        'urutan' => $maxOrder + 1,
                        'is_active' => true,
                    ]
                );
            }

            AuditLogService::log('ADD_ROOM_CUSTOM_CHECKLIST', 'schedules', $room->id, null, [
                'checklist_item_id' => $item->id,
                'nama_item' => $item->nama_item,
                'frekuensi' => $freqEnum->value,
                'shift_count' => $shifts->count(),
            ]);

            return $this->success([
                'checklist_item_id' => $item->id,
                'nama_item' => $item->nama_item,
                'frekuensi' => $freqEnum->value,
            ], 'Checklist tambahan khusus ruangan berhasil ditambahkan.', 201);
        });
    }

    /**
     * DELETE /rooms/{id}/custom-checklists/{checklistItemId} (admin, supervisor)
     * Hapus atau nonaktifkan jadwal item tambahan khusus dari ruangan ini
     * (menjaga riwayat jika sudah memiliki tugas, tanpa menghapus master item / ruangan lain).
     */
    public function destroyCustomChecklist($id, $checklistItemId)
    {
        $room = Room::findOrFail($id);

        $schedules = \App\Models\Schedule::where('room_id', $room->id)
            ->where('checklist_item_id', $checklistItemId)
            ->get();

        if ($schedules->isEmpty()) {
            return $this->error('Item checklist tambahan tidak ditemukan pada ruangan ini.', [], 404);
        }

        $removed = 0;
        $deactivated = 0;

        DB::transaction(function () use ($schedules, &$removed, &$deactivated) {
            foreach ($schedules as $schedule) {
                if (\App\Models\Task::where('schedule_id', $schedule->id)->exists()) {
                    $schedule->update(['is_active' => false]);
                    $deactivated++;
                } else {
                    $schedule->delete();
                    $removed++;
                }
            }
        });

        AuditLogService::log('REMOVE_ROOM_CUSTOM_CHECKLIST', 'schedules', $room->id, [
            'checklist_item_id' => $checklistItemId,
            'deleted_schedules' => $removed,
            'deactivated_schedules' => $deactivated,
        ], null);

        return $this->success([
            'deleted_schedules' => $removed,
            'deactivated_schedules' => $deactivated,
        ], 'Checklist tambahan berhasil dihapus dari ruangan ini.');
    }
}

