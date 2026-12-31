<?php

namespace Database\Seeders;

use App\Models\Building;
use App\Models\CsRoster;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Seeder Rotasi Jadwal Bulanan OB — Desember 2026 (31 kolom terlihat D..AG + AK,
 * mengabaikan kolom tersembunyi AH..AJ pada Excel).
 * Aman dijalankan berulang (updateOrCreate).
 */
class ObRosterSeeder extends Seeder
{
    private const YEAR = 2026;
    private const MONTH = 12;

    // Urutan hari 1..31 Desember 2026 (1 Des = Selasa, 25 Des = Hari Raya Natal, 31 Des = Kamis)
    private const ROSTER_DATA = [
        [
            'nip' => '73324', // Muhammad Nadif (Office)
            'building' => 'GD-A',
            'days' => ['P','P','S','S','X','P','P','P','P','S','S','P','X','S','S','S','P','P','X','P','P','P','P','S','X','P','X','S','S','S','P'],
        ],
        [
            'nip' => '73325', // M. Dhori Yahya (Office)
            'building' => 'GD-A',
            'days' => ['S','S','P','P','P','X','S','S','S','P','P','X','P','P','P','P','S','S','P','X','S','S','S','P','X','X','P','P','P','P','S'],
        ],
        [
            'nip' => '141', // Dwi Widiarman (Kantin & Outdoor)
            'building' => 'GD-C',
            'days' => ['S','S','P','P','X','S','P','P','P','S','S','P','X','S','S','S','P','P','X','P','P','P','P','S','X','X','S','S','S','S','P'],
        ],
        [
            'nip' => '696', // Fatkhur Rozi (Kantin & Outdoor)
            'building' => 'GD-C',
            'days' => ['P','P','S','S','P','X','S','S','S','P','P','X','S','P','P','P','S','S','S','X','S','S','S','P','X','P','X','P','P','P','S'],
        ],
        [
            'nip' => '131', // Sarmin Gunawan (Kantin & Outdoor)
            'building' => 'GD-C',
            'days' => ['P','P','S','S','S','X','S','S','S','P','P','X','P','P','P','P','S','S','X','S','S','S','S','P','X','X','P','P','P','P','S'],
        ],
        [
            'nip' => '73334', // Lipinarko (Kantin & Outdoor / Gedung B)
            'building' => 'GD-B',
            'days' => ['S','S','P','P','X','P','P','P','P','S','S','S','X','S','S','S','P','P','P','X','P','P','P','S','P','S','X','S','S','S','P'],
        ],
        [
            'nip' => '162', // Pitono (QC - QA / Gedung D)
            'building' => 'GD-D',
            'days' => ['P','P','P','P','P','X','P','P','P','P','P','P','X','P','P','P','P','P','P','X','P','P','P','P','P','P','X','P','P','P','P'],
        ],
    ];

    public function run(): void
    {
        $admin = User::where('email', 'admin@cams.com')->first();
        $buildings = Building::whereIn('kode_gedung', ['GD-A', 'GD-B', 'GD-C', 'GD-D'])
            ->get()
            ->keyBy('kode_gedung');

        $saved = 0;

        foreach (self::ROSTER_DATA as $entry) {
            $user = User::where('nip', $entry['nip'])->first();
            if (!$user) {
                $this->command?->warn("OB dengan NIP {$entry['nip']} tidak ditemukan, dilewati.");
                continue;
            }

            $buildingId = $buildings->get($entry['building'])?->id;

            foreach ($entry['days'] as $idx => $code) {
                $day = $idx + 1;
                $date = sprintf('%04d-%02d-%02d', self::YEAR, self::MONTH, $day);
                $note = $day === 25 ? 'HR - Hari Raya Natal' : null;

                CsRoster::updateOrCreate(
                    [
                        'cs_user_id' => $user->id,
                        'tanggal' => $date,
                    ],
                    [
                        'shift_code' => $code,
                        'building_id' => $buildingId,
                        'catatan' => $note,
                        'updated_by' => $admin?->id,
                    ]
                );
                $saved++;
            }
        }

        $this->command?->info("ObRosterSeeder selesai: {$saved} sel jadwal Desember 2026 disimpan.");
    }
}
