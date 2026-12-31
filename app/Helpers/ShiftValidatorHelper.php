<?php

namespace App\Helpers;

use App\Models\Shift;
use Carbon\Carbon;

class ShiftValidatorHelper
{
    public static function isWeekend(Carbon|string|null $date = null): bool
    {
        $d = $date instanceof Carbon
            ? $date->copy()->timezone('Asia/Jakarta')
            : ($date ? Carbon::parse($date, 'Asia/Jakarta') : Carbon::now('Asia/Jakarta'));

        return $d->isWeekend();
    }

    /**
     * Apakah kode_shift termasuk varian Weekday (`-WD`), Weekend (`-WE`), atau umum.
     */
    public static function shiftMatchesDate(Shift $shift, Carbon|string $date): bool
    {
        $code = strtoupper((string) $shift->kode_shift);
        $isWeekend = self::isWeekend($date);

        if (str_ends_with($code, '-WE')) {
            return $isWeekend;
        }
        if (str_ends_with($code, '-WD')) {
            return !$isWeekend;
        }

        return true;
    }

    /**
     * Petakan kode roster ('P' | 'S') + tanggal ke master Shift yang tepat (WD vs WE).
     */
    public static function resolveShiftForCode(string $rosterCode, Carbon|string $date): ?Shift
    {
        $prefix = strtoupper(trim($rosterCode));
        if (!in_array($prefix, ['P', 'S'], true)) {
            return null;
        }

        $suffix = self::isWeekend($date) ? 'WE' : 'WD';
        $targetCode = "{$prefix}-{$suffix}";

        return Shift::where('is_active', true)
            ->where(function ($q) use ($targetCode, $prefix) {
                $q->where('kode_shift', $targetCode)
                  ->orWhere('kode_shift', $prefix);
            })
            ->orderByRaw('CASE WHEN kode_shift = ? THEN 0 ELSE 1 END', [$targetCode])
            ->first();
    }

    public static function isWithinShift(Shift $shift, ?Carbon $now = null): bool
    {
        $now = ($now ? $now->copy() : Carbon::now('Asia/Jakarta'))->timezone('Asia/Jakarta');

        if (!self::shiftMatchesDate($shift, $now)) {
            return false;
        }

        $mulai = Carbon::createFromTimeString($shift->jam_mulai, 'Asia/Jakarta')
            ->setDate($now->year, $now->month, $now->day);
        $selesai = Carbon::createFromTimeString($shift->jam_selesai, 'Asia/Jakarta')
            ->setDate($now->year, $now->month, $now->day);

        $bufferMinutes = (int) \App\Helpers\SettingHelper::get('buffer_shift_minutes', 30);
        $mulaiB = $mulai->copy()->subMinutes($bufferMinutes);
        $selesaiB = $selesai->copy()->addMinutes($bufferMinutes);

        if ($shift->is_overnight) {
            return $now->gte($mulaiB) || $now->lte($selesaiB);
        }
        return $now->between($mulaiB, $selesaiB);
    }

    public static function getCurrentShift(?Carbon $now = null): ?Shift
    {
        $now = ($now ? $now->copy() : Carbon::now('Asia/Jakarta'))->timezone('Asia/Jakarta');
        $shifts = Shift::where('is_active', true)->get()
            ->filter(fn (Shift $s) => self::shiftMatchesDate($s, $now))
            ->values();

        // 1. Cek kecocokan tepat tanpa buffer toleransi (mencegah tumpang tindih)
        foreach ($shifts as $shift) {
            $mulai = Carbon::createFromTimeString($shift->jam_mulai, 'Asia/Jakarta')
                ->setDate($now->year, $now->month, $now->day);
            $selesai = Carbon::createFromTimeString($shift->jam_selesai, 'Asia/Jakarta')
                ->setDate($now->year, $now->month, $now->day);

            $isMatch = $shift->is_overnight
                ? ($now->gte($mulai) || $now->lte($selesai))
                : $now->between($mulai, $selesai);

            if ($isMatch) {
                return $shift;
            }
        }

        // 2. Cek kecocokan menggunakan buffer toleransi jika tidak ada kecocokan tepat
        foreach ($shifts as $shift) {
            if (self::isWithinShift($shift, $now)) {
                return $shift;
            }
        }

        return null;
    }

    public static function calculateDueDatetime(Shift $shift, string $taskDate): Carbon
    {
        $date = Carbon::parse($taskDate, 'Asia/Jakarta');
        if ($shift->is_overnight) {
            return $date->copy()->addDay()->setTimeFromTimeString($shift->jam_selesai);
        }
        return $date->copy()->setTimeFromTimeString($shift->jam_selesai);
    }
}
