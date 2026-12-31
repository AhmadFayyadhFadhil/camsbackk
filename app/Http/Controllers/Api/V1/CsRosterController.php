<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Models\CsRoster;
use App\Models\User;
use App\Services\AuditLogService;
use App\Traits\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CsRosterController extends Controller
{
    use ApiResponse;

    /**
     * GET /cs-rosters?month=2026-12
     * Mengembalikan matriks jadwal bulanan seluruh OB beserta ringkasan per tanggal.
     */
    public function index(Request $request)
    {
        $monthParam = (string) $request->get('month', Carbon::now('Asia/Jakarta')->format('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
            return $this->error('Format bulan tidak valid. Gunakan YYYY-MM.', [], 422);
        }

        $start = Carbon::createFromFormat('Y-m-d', "{$monthParam}-01", 'Asia/Jakarta')->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $daysInMonth = (int) $start->daysInMonth;

        $staff = User::query()
            ->whereHas('roles', fn ($q) => $q->where('name', RoleEnum::CS->value))
            ->with(['activeAssignment.building:id,kode_gedung,nama_gedung'])
            ->orderByRaw("CASE employment_type WHEN 'outsourcing' THEN 1 WHEN 'tetap' THEN 2 WHEN 'harian' THEN 3 ELSE 4 END")
            ->orderBy('nip')
            ->orderBy('full_name')
            ->get();

        $rosters = CsRoster::query()
            ->with('building:id,kode_gedung,nama_gedung')
            ->whereBetween('tanggal', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->groupBy('cs_user_id');

        $dayNames = ['MIN', 'SEN', 'SEL', 'RAB', 'KAM', 'JUM', 'SAB'];
        $days = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $date = $start->copy()->day($d);
            $days[] = [
                'day' => $d,
                'date' => $date->toDateString(),
                'day_name' => $dayNames[(int) $date->format('w')],
                'is_weekend' => $date->isWeekend(),
            ];
        }

        $dailyTotals = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dailyTotals[$d] = ['P' => 0, 'S' => 0, 'X' => 0, 'HR' => 0, 'working' => 0];
        }

        $rows = $staff->map(function (User $u) use ($rosters, $daysInMonth, &$dailyTotals) {
            $userRosters = ($rosters->get($u->id) ?? collect())->keyBy(
                fn (CsRoster $r) => (int) Carbon::parse($r->tanggal)->format('j')
            );

            $cells = [];
            $defaultBuilding = $u->activeAssignment?->building;
            $firstRosterBuilding = $userRosters->first()?->building;
            $areaBuilding = $firstRosterBuilding ?? $defaultBuilding;

            for ($d = 1; $d <= $daysInMonth; $d++) {
                $r = $userRosters->get($d);
                if ($r) {
                    $code = $r->shift_code;
                    $cells[$d] = [
                        'shift_code' => $code,
                        'building_id' => $r->building_id,
                        'catatan' => $r->catatan,
                    ];
                    if (isset($dailyTotals[$d][$code])) {
                        $dailyTotals[$d][$code]++;
                    }
                    if (in_array($code, [CsRoster::CODE_PAGI, CsRoster::CODE_SIANG], true)) {
                        $dailyTotals[$d]['working']++;
                    }
                } else {
                    $cells[$d] = null;
                }
            }

            return [
                'user_id' => $u->id,
                'nip' => $u->nip,
                'full_name' => $u->full_name,
                'employment_type' => $u->employment_type ?? 'tetap',
                'is_active' => (bool) $u->is_active,
                'building' => $areaBuilding ? [
                    'id' => $areaBuilding->id,
                    'kode_gedung' => $areaBuilding->kode_gedung,
                    'nama_gedung' => $areaBuilding->nama_gedung,
                ] : null,
                'cells' => $cells,
            ];
        })->values();

        return $this->success([
            'month' => $monthParam,
            'days' => $days,
            'rows' => $rows,
            'daily_totals' => $dailyTotals,
            'shift_legend' => [
                'weekday' => [
                    'P' => '06:00 - 14:00',
                    'S' => '14:00 - 22:00',
                ],
                'weekend' => [
                    'P' => '06:00 - 11:30',
                    'S' => '14:00 - 19:30',
                ],
            ],
        ], 'Roster bulanan OB berhasil diambil.');
    }

    /**
     * PUT /cs-rosters/cell
     * Update satu sel jadwal harian (cs_user_id + tanggal).
     */
    public function upsertCell(Request $request)
    {
        $data = $request->validate([
            'cs_user_id' => ['required', 'uuid', 'exists:users,id'],
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'shift_code' => ['nullable', 'string', Rule::in(CsRoster::VALID_CODES)],
            'building_id' => ['nullable', 'uuid', 'exists:buildings,id'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ]);

        if (empty($data['shift_code'])) {
            CsRoster::where('cs_user_id', $data['cs_user_id'])
                ->whereDate('tanggal', $data['tanggal'])
                ->delete();

            AuditLogService::log('DELETE_CS_ROSTER_CELL', 'cs_rosters', null, $data, null);

            return $this->success(null, 'Jadwal tanggal tersebut dikosongkan.');
        }

        $roster = CsRoster::updateOrCreate(
            [
                'cs_user_id' => $data['cs_user_id'],
                'tanggal' => $data['tanggal'],
            ],
            [
                'shift_code' => strtoupper($data['shift_code']),
                'building_id' => $data['building_id'] ?? null,
                'catatan' => $data['catatan'] ?? null,
                'updated_by' => $request->user()?->id,
            ]
        );

        AuditLogService::log('UPSERT_CS_ROSTER_CELL', 'cs_rosters', $roster->id, null, $roster->toArray());

        return $this->success([
            'id' => $roster->id,
            'cs_user_id' => $roster->cs_user_id,
            'tanggal' => $roster->tanggal?->toDateString(),
            'shift_code' => $roster->shift_code,
            'building_id' => $roster->building_id,
            'catatan' => $roster->catatan,
        ], 'Sel roster berhasil diperbarui.');
    }
}
