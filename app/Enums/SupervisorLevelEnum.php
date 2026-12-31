<?php

namespace App\Enums;

/**
 * Jenjang hierarki di dalam role `supervisor` (1 = terendah, 4 = tertinggi).
 * Hanya Supervisi 1 (Kusnan Suhudi) yang wajib melakukan inspeksi fisik di lokasi.
 */
enum SupervisorLevelEnum: string
{
    case SUPERVISI_1 = 'supervisi_1'; // Kusnan Suhudi (NIP. 192)       - wajib cek lokasi
    case SUPERVISI_2 = 'supervisi_2'; // Winaryo (NIP. 394)             - approve dari ruangan
    case SUPERVISI_3 = 'supervisi_3'; // Denny Herlambang (NIP. 879)    - approve dari ruangan
    case SUPERVISI_4 = 'supervisi_4'; // Melodi Bella Astria (NIP. 1192) - approver akhir dari ruangan

    public function rank(): int
    {
        return match ($this) {
            self::SUPERVISI_1 => 1,
            self::SUPERVISI_2 => 2,
            self::SUPERVISI_3 => 3,
            self::SUPERVISI_4 => 4,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::SUPERVISI_1 => 'Supervisi 1 (Cek Lokasi)',
            self::SUPERVISI_2 => 'Supervisi 2',
            self::SUPERVISI_3 => 'Supervisi 3',
            self::SUPERVISI_4 => 'Supervisi 4 (Approver Akhir)',
        };
    }

    public function requiresOnsiteCheck(): bool
    {
        return $this === self::SUPERVISI_1;
    }
}
