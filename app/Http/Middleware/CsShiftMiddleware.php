<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Enums\RoleEnum;
use App\Helpers\ShiftValidatorHelper;
use App\Models\CsRoster;
use Carbon\Carbon;

class CsShiftMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->hasRole(RoleEnum::CS)) {
            // OB Harian / tidak terikat (mis. Nur Hidayat F111) bebas blokir jadwal shift selama akunnya Aktif
            if ($user->isDailyWorker()) {
                return $next($request);
            }

            $today = Carbon::now('Asia/Jakarta')->toDateString();
            $roster = CsRoster::where('cs_user_id', $user->id)
                ->whereDate('tanggal', $today)
                ->first();

            // Jika roster hari ini sudah tercatat, gunakan aturan rotasi harian (P/S/X/HR)
            if ($roster) {
                if ($roster->isDayOff()) {
                    $label = $roster->shift_code === CsRoster::CODE_HARI_RAYA ? 'Hari Raya (HR)' : 'Libur (X)';
                    return response()->json([
                        'success' => false,
                        'message' => "Akses ditolak: Anda terjadwal {$label} hari ini."
                    ], 403);
                }

                $shift = ShiftValidatorHelper::resolveShiftForCode($roster->shift_code, $today);
                if ($shift && !ShiftValidatorHelper::isWithinShift($shift)) {
                    return response()->json([
                        'success' => false,
                        'message' => "Akses ditolak: di luar jam shift {$shift->nama_shift} (" . substr($shift->jam_mulai, 0, 5) . " - " . substr($shift->jam_selesai, 0, 5) . ")."
                    ], 403);
                }

                return $next($request);
            }

            // Fallback ke cs_assignment bila roster tanggal hari ini belum diisi
            $assignment = $user->activeAssignment;
            if (!$assignment) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses ditolak: Anda tidak memiliki penugasan hari ini.'
                ], 403);
            }

            $shift = ShiftValidatorHelper::getCurrentShift();
            if (!$shift) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses ditolak: di luar jam operasional shift kerja apa pun.'
                ], 403);
            }
        }

        return $next($request);
    }
}
