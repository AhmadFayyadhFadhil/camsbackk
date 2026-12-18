<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\RoomAreaRequest;
use App\Models\Room;
use App\Models\RoomArea;
use App\Services\AuditLogService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RoomAreaController extends Controller
{
    use ApiResponse;

    /**
     * Format satu record RoomArea untuk response API.
     */
    private function formatArea(RoomArea $area): array
    {
        return [
            'id' => $area->id,
            'nomor' => $area->nomor,
            'nama_area' => $area->nama_area,
            'name' => $area->nama_area,
            'urutan' => (int) $area->urutan,
            'is_active' => (bool) $area->is_active,
            'rooms_count' => (int) ($area->rooms_count ?? $area->rooms()->count()),
        ];
    }

    /**
     * GET /room-areas
     * Daftar area ruangan berurutan sesuai urutan master data.
     */
    public function index(Request $request)
    {
        $areas = RoomArea::query()
            ->when($request->has('is_active') && $request->get('is_active') !== '', function ($q) use ($request) {
                $q->where('is_active', filter_var($request->get('is_active'), FILTER_VALIDATE_BOOLEAN));
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = $request->get('search');
                $q->where(function ($sub) use ($search) {
                    $sub->where('nomor', 'like', "%{$search}%")
                        ->orWhere('nama_area', 'like', "%{$search}%");
                });
            })
            ->withCount('rooms')
            ->orderBy('urutan')
            ->orderBy('nama_area')
            ->get()
            ->map(fn (RoomArea $area) => $this->formatArea($area));

        return $this->success($areas, 'Daftar area ruangan berhasil diambil.');
    }

    /**
     * GET /room-areas/{id}
     */
    public function show(string $id)
    {
        $area = RoomArea::withCount('rooms')->findOrFail($id);

        return $this->success($this->formatArea($area), 'Detail area ruangan berhasil diambil.');
    }

    /**
     * POST /room-areas (admin, supervisor)
     */
    public function store(RoomAreaRequest $request)
    {
        $data = $request->validated();

        $area = RoomArea::create([
            'nomor' => $data['nomor'],
            'nama_area' => $data['nama_area'],
            'urutan' => $data['urutan'] ?? (((int) RoomArea::max('urutan')) + 1),
            'is_active' => array_key_exists('is_active', $data) && $data['is_active'] !== null
                ? (bool) $data['is_active']
                : true,
        ]);

        $area->loadCount('rooms');

        AuditLogService::log('CREATE_ROOM_AREA', 'room_areas', $area->id, null, $area->toArray());

        return $this->success($this->formatArea($area), 'Area ruangan berhasil ditambahkan.', 201);
    }

    /**
     * PUT/PATCH /room-areas/{id} (admin, supervisor)
     */
    public function update(RoomAreaRequest $request, string $id)
    {
        $area = RoomArea::findOrFail($id);
        $oldData = $area->toArray();
        $data = $request->validated();

        $area->update([
            'nomor' => $data['nomor'],
            'nama_area' => $data['nama_area'],
            'urutan' => $data['urutan'] ?? $area->urutan,
            'is_active' => array_key_exists('is_active', $data) && $data['is_active'] !== null
                ? (bool) $data['is_active']
                : $area->is_active,
        ]);

        $area->loadCount('rooms');

        AuditLogService::log('UPDATE_ROOM_AREA', 'room_areas', $area->id, $oldData, $area->toArray());

        return $this->success($this->formatArea($area), 'Area ruangan berhasil diperbarui.');
    }

    /**
     * DELETE /room-areas/{id} (admin, supervisor)
     */
    public function destroy(string $id)
    {
        $area = RoomArea::withCount('rooms')->findOrFail($id);
        $oldData = $area->toArray();
        $roomsCount = (int) $area->rooms_count;

        DB::transaction(function () use ($area) {
            Room::withTrashed()
                ->where('room_area_id', $area->id)
                ->update([
                    'room_area_id' => null,
                    'urutan_area' => null,
                ]);

            $area->delete();
        });

        AuditLogService::log('DELETE_ROOM_AREA', 'room_areas', $oldData['id'], $oldData, null);

        $message = $roomsCount > 0
            ? "Area ruangan berhasil dihapus. {$roomsCount} ruangan terkait kini berstatus belum memiliki area."
            : 'Area ruangan berhasil dihapus.';

        return $this->success(['detached_rooms' => $roomsCount], $message);
    }
}
