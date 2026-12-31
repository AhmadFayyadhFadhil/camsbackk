<?php

namespace App\Enums;

/**
 * Tahap workflow verifikasi Checklist Harian (4 level berjenjang):
 *   CS submit -> Supervisi 1 (cek lokasi) -> Supervisi 2 -> Supervisi 3 -> Supervisi 4 (selesai)
 */
enum VerificationStageEnum: string
{
    case PENDING_VERIFICATION = 'pending_verification';     // menunggu Supervisi 1 (Kusnan, cek lokasi; atau dialihkan ke Winaryo)
    case PENDING_SUPERVISI_2 = 'pending_supervisi_2';       // lolos S1, menunggu Supervisi 2 (Winaryo, dari ruangan)
    case PENDING_SUPERVISI_3 = 'pending_supervisi_3';       // lolos S2, menunggu Supervisi 3 (Denny, dari ruangan)
    case PENDING_FINAL_APPROVAL = 'pending_final_approval'; // lolos S3, menunggu Supervisi 4 (Melodi, approver akhir)
    case COMPLETED = 'completed';                           // approval akhir selesai
    case REJECTED = 'rejected';                             // dikembalikan ke CS
}
