<?php

namespace App\Services;

use App\Models\Schedule;
use App\Models\Task;
use App\Models\CsAssignment;
use App\Models\CsRoster;
use App\Enums\FrequencyEnum;
use App\Enums\TaskStatusEnum;
use App\Helpers\ShiftValidatorHelper;
use Carbon\Carbon;

class TaskGeneratorService
{
    /**
     * Membuat task harian berdasarkan schedule aktif, pembedaan Weekday/Weekend,
     * dan prioritas penugasan OB dari `cs_rosters` (P/S/X/HR) dengan fallback ke `cs_assignments`.
     *
     * @param Carbon $targetDate
     * @return array Summary of generated and skipped tasks
     */
    public function generateForDate(Carbon $targetDate): array
    {
        $generated  = 0;
        $skipped    = 0;
        $dateString = $targetDate->toDateString();
        $dayOfWeek  = (int) $targetDate->format('w'); // 0=Minggu s/d 6=Sabtu
        $dayOfMonth = (int) $targetDate->format('j'); // 1-31

        $schedules = Schedule::with(['room.building.shifts', 'shift'])
            ->where('is_active', true)
            ->whereHas('room', function ($q) {
                $q->where('is_active', true)->whereHas('building', function ($b) {
                    $b->where('is_active', true);
                });
            })
            ->get();

        // Preload roster tanggal target agar tidak N+1
        $rostersForDate = CsRoster::whereDate('tanggal', $dateString)
            ->whereIn('shift_code', [CsRoster::CODE_PAGI, CsRoster::CODE_SIANG])
            ->get();
        $hasRosterForDate = CsRoster::whereDate('tanggal', $dateString)->exists();

        foreach ($schedules as $schedule) {
            if (!$schedule->room || !$schedule->room->building || !$schedule->shift) {
                continue;
            }

            // Validasi: Shift dari jadwal ini harus aktif di gedung ruangan tersebut
            $activeBuildingShiftIds = $schedule->room->building->shifts->pluck('id')->toArray();
            if (!in_array($schedule->shift_id, $activeBuildingShiftIds)) {
                $schedule->update(['is_active' => false]);
                continue;
            }

            // Filter Weekday (-WD) vs Weekend (-WE) agar tidak generate task ganda
            if (!ShiftValidatorHelper::shiftMatchesDate($schedule->shift, $targetDate)) {
                continue;
            }

            // 1. Filter frekuensi
            if ($schedule->frekuensi === FrequencyEnum::MINGGUAN && $schedule->hari_minggu !== $dayOfWeek) {
                continue;
            }
            if ($schedule->frekuensi === FrequencyEnum::BULANAN && $schedule->tanggal_bulan !== $dayOfMonth) {
                continue;
            }

            // 2. Idempotent check — jangan buat duplikat
            $exists = Task::where('schedule_id', $schedule->id)
                ->where('tanggal_task', $dateString)
                ->exists();
            if ($exists) {
                $skipped++;
                continue;
            }

            // 3. Tentukan CS yang bertugas:
            //    - Prioritas 1: `cs_rosters` tanggal ini (hanya P/S, skip X/HR)
            //    - Fallback: `cs_assignments` aktif jika belum ada data roster sama sekali di tanggal ini
            $csUserId = null;
            $shiftPrefix = strtoupper(explode('-', (string) $schedule->shift->kode_shift)[0]);

            if ($hasRosterForDate) {
                $matchedRoster = $rostersForDate
                    ->where('shift_code', $shiftPrefix)
                    ->first(fn (CsRoster $r) => $r->building_id === $schedule->room->building_id);

                if (!$matchedRoster) {
                    $matchedRoster = $rostersForDate->first(fn (CsRoster $r) => $r->shift_code === $shiftPrefix);
                }

                $csUserId = $matchedRoster?->cs_user_id;
            } else {
                $assignment = CsAssignment::where('building_id', $schedule->room->building_id)
                    ->where('tanggal_mulai', '<=', $dateString)
                    ->where(function ($q) use ($dateString) {
                        $q->whereNull('tanggal_selesai')
                          ->orWhere('tanggal_selesai', '>=', $dateString);
                    })
                    ->where(function ($q) use ($schedule) {
                        $q->where('shift_id', $schedule->shift_id)
                          ->orWhereNull('shift_id');
                    })
                    ->orderByRaw('CASE WHEN shift_id IS NULL THEN 1 ELSE 0 END ASC')
                    ->first();

                $csUserId = $assignment?->cs_user_id;
            }

            // 4. Hitung due_datetime
            $due = ShiftValidatorHelper::calculateDueDatetime($schedule->shift, $dateString);

            // 5. Buat task
            Task::create([
                'schedule_id'        => $schedule->id,
                'room_id'            => $schedule->room_id,
                'cs_user_id'         => $csUserId,
                'shift_id'           => $schedule->shift_id,
                'tanggal_task'       => $dateString,
                'target_jam_mulai'   => $schedule->target_jam_mulai,
                'target_jam_selesai' => $schedule->target_jam_selesai,
                'status'             => TaskStatusEnum::PENDING,
                'due_datetime'       => $due,
            ]);

            $generated++;
        }

        return ['generated' => $generated, 'skipped' => $skipped];
    }
}
