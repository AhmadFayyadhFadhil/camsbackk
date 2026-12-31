<?php

namespace Database\Seeders;

use App\Enums\RoleEnum;
use App\Enums\SupervisorLevelEnum;
use App\Models\Building;
use App\Models\CsAssignment;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomArea;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserRole;
use App\Services\QrCodeService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Seeder Data Resmi PT Widatra Bhakti (Pengganti Data Dummy).
 *
 * - Menghapus seluruh data dummy operasional (gedung, area, ruangan, shift, user dummy, tugas, jadwal, temuan, dll.)
 * - Tetap mempertahankan akun System Admin (admin@cams.com) dan Pelapor (pelapor@cams.com)
 * - Mengisi:
 *   - 4 Master Shift (Weekday & Weekend)
 *   - 4 Gedung (GD-A..GD-D) & 4 Area Ruangan (1..4)
 *   - 77 Ruangan dengan kode rapi berurutan (A.1–A.38, B.1–B.12, C.1–C.21, D.1–D.6) & koordinat GPS bersih
 *   - 4 Akun Supervisi (S1 Kusnan wajib cek lokasi; S2 Winaryo, S3 Denny, S4 Melodi dari ruangan)
 *   - 8 Akun OB (4 Tetap, 3 Outsourcing, 1 Harian/fleksibel Nur Hidayat NIP F111)
 *   - Penugasan aktif awal untuk 7 OB terjadwal (Desember 2026)
 * - Password default semua akun baru: `password`
 */
class OfficialWidatraSeeder extends Seeder
{
    private const DEFAULT_PASSWORD = 'password';

    private const BUILDINGS = [
        [
            'code' => 'GD-A',
            'name' => 'GEDUNG A (OFFICE)',
            'area_nomor' => '1',
            'area_name' => 'OFFICE',
            'radius_meter' => 100,
            'rooms' => [
                ['A.1',  'Lobby',                         -7.6452028, 112.6934419],
                ['A.2',  'Ruang VVIP Lobby',              -7.6451294, 112.6933853],
                ['A.3',  'Ruang Dokumen HRD',             -7.6453082, 112.6935351],
                ['A.4',  'Ruang WIDA 12',                 -7.6453401, 112.6935958],
                ['A.5',  'Ruang Kasir',                   -7.6453643, 112.6936246],
                ['A.6',  'Ruang IT Dept. Head',           -7.6453597, 112.6936206],
                ['A.7',  'Ruang Dokumen FA 1',            -7.6453627, 112.6936069],
                ['A.8',  'Ruang FA Dept. Head',           -7.6453587, 112.6936153],
                ['A.9',  'Ruang Payroll',                 -7.6453583, 112.6936059],
                ['A.10', 'Ruang Server IT',               -7.6453540, 112.6936052],
                ['A.11', 'Ruang HRD&GA Dept. Head',       -7.6453873, 112.6936411],
                ['A.12', 'Ruang SC Dept. Head',           -7.6454398, 112.6936914],
                ['A.13', 'Cubicle FA',                    -7.6453557, 112.6936069],
                ['A.14', 'Cubicle IT',                    -7.6453743, 112.6936240],
                ['A.15', 'Cubicle GA',                    -7.6453766, 112.6936330],
                ['A.16', 'Cubicle SC',                    -7.6454275, 112.6936873],
                ['A.17', 'Ruang Sekretaris',              -7.6454408, 112.6936880],
                ['A.18', 'Ruang WIDA 3',                  -7.6454477, 112.6937769],
                ['A.19', 'Ruang BOD',                     -7.6454584, 112.6937705],
                ['A.20', 'Ruang HRD & GA Div. Head',      -7.6454720, 112.6937722],
                ['A.21', 'Ruang Asst. to PGM',            -7.6454790, 112.6937799],
                ['A.22', 'Ruang Factory Director',        -7.6455268, 112.6938067],
                ['A.23', 'Ruang PGM',                     -7.6454810, 112.6938060],
                ['A.24', 'Ruang Dokumen TD',              -7.6458079, 112.6940427],
                ['A.25', 'Ruang TD Dept. Head',           -7.6453401, 112.6937078],
                ['A.26', 'Ruang IARM Div. Head',          -7.6454747, 112.6937993],
                ['A.27', 'Ruang QA Dept. Head',           -7.6454683, 112.6937953],
                ['A.28', 'Ruang Dokumen QA',              -7.6454713, 112.6938161],
                ['A.29', 'Ruang Staff QA',                -7.6454727, 112.6938023],
                ['A.30', 'Ruang Pantry',                  -7.6454647, 112.6938141],
                ['A.31', 'Cubicle TD',                    -7.6454896, 112.6938023],
                ['A.32', 'Cubicle QA',                    -7.6454683, 112.6937966],
                ['A.33', 'Ruang Peralatan OB',            -7.6454610, 112.6937852],
                ['A.34', 'Ruang Laktasi',                 -7.6454627, 112.6937903],
                ['A.35', 'Ruang Pencucian Office',        -7.6454477, 112.6937805],
                ['A.36', 'Musholla Office',               -7.6454507, 112.6937997],
                ['A.37', 'Toilet Tamu Office',            -7.6453241, 112.6935626],
                ['A.38', 'Toilet Karyawan Office',        -7.6454501, 112.6937876],
            ],
        ],
        [
            'code' => 'GD-B',
            'name' => 'GEDUNG B (AREA LUAR OFFICE)',
            'area_nomor' => '2',
            'area_name' => 'AREA LUAR OFFICE',
            'radius_meter' => 150,
            'rooms' => [
                ['B.1',  'Ruang Pos Security',            -7.6451188, 112.6929605],
                ['B.2',  'Ruang Ganti Security',          -7.6451174, 112.6929692],
                ['B.3',  'Ruang Tangga Bawah Lobby',      -7.6451311, 112.6933048],
                ['B.4',  'Tangga Menuju Ruang Teknik',    -7.6452749, 112.6934530],
                ['B.5',  'Ruang HSE',                     -7.6459229, 112.6935767],
                ['B.6',  'Ruang PPKK',                    -7.6459306, 112.6935727],
                ['B.7',  'Ruang SPSI',                    -7.6460339, 112.6935469],
                ['B.8',  'Smoking Area Selatan PPKK',     -7.6460043, 112.6935408],
                ['B.9',  'Toilet Security',               -7.6451121, 112.6929920],
                ['B.10', 'Toilet Ruang PPKK',             -7.6459774, 112.6935435],
                ['B.11', 'Toilet Ruang SPSI',             -7.6460336, 112.6934989],
                ['B.12', 'Toilet HSE',                    -7.6460695, 112.6935117],
            ],
        ],
        [
            'code' => 'GD-C',
            'name' => 'GEDUNG C (AREA GEDUNG LUAR)',
            'area_nomor' => '3',
            'area_name' => 'AREA GEDUNG LUAR',
            'radius_meter' => 250,
            'rooms' => [
                ['C.1',  'Ruang Office TD Workshop',            -7.6450962, 112.6942395],
                ['C.2',  'Toilet TD',                           -7.6450739, 112.6943220],
                ['C.3',  'Kantin Lantai 1',                     -7.6449559, 112.6941339],
                ['C.4',  'Kantin Lantai 2',                     -7.6447738, 112.6941017],
                ['C.5',  'Smoking Area Kantin',                 -7.6443119, 112.6940035],
                ['C.6',  'Toilet Kantin',                       -7.6448965, 112.6941081],
                ['C.7',  'Ruang Training',                      -7.6446815, 112.6939049],
                ['C.8',  'Masjid & Tempat Wudhu',               -7.6447403, 112.6947458],
                ['C.9',  'Toilet Masjid',                       -7.6448267, 112.6947589],
                ['C.10', 'Tangga & Koridor Factory 2',          -7.6436922, 112.6947663],
                ['C.11', 'Toilet Factory 2',                    -7.6438015, 112.6946670],
                ['C.12', 'Ruang Meeting Visitor Factory 2',     -7.6432938, 112.6949661],
                ['C.13', 'Tangga & Visitor Koridor Factory 2',  -7.6432908, 112.6949812],
                ['C.14', 'Toilet Visitor Factory 2',            -7.6432626, 112.6950673],
                ['C.15', 'Toilet Forklift Station',             -7.6432958, 112.6946804],
                ['C.16', 'Ruang Tunggu Driver',                 -7.6432828, 112.6944089],
                ['C.17', 'Toilet Ruang Tunggu Driver',          -7.6433071, 112.6943840],
                ['C.18', 'Pos 2 Security',                      -7.6431752, 112.6942811],
                ['C.19', 'Toilet Pos 2 Security',               -7.6431951, 112.6942845],
                ['C.20', 'Ruang Office SC Atas Gudang 7',       -7.6429901, 112.6936122],
                ['C.21', 'Toilet Gudang 7',                     -7.6431366, 112.6934590],
            ],
        ],
        [
            'code' => 'GD-D',
            'name' => 'GEDUNG D (AREA LABORATORIUM)',
            'area_nomor' => '4',
            'area_name' => 'AREA LABORATORIUM',
            'radius_meter' => 150,
            'rooms' => [
                ['D.1', 'Office QC',                  -7.6456760, 112.6937634],
                ['D.2', 'Laboratorium Mikrobiologi',  -7.6455843, 112.6936766],
                ['D.3', 'Laboratorium Kimia',         -7.6454966, 112.6936018],
                ['D.4', 'Laboratorium TD',            -7.6449868, 112.6940897],
                ['D.5', 'Retained Sample',            -7.6433709, 112.6942479],
                ['D.6', 'Laboratorium QC Factory 2',  -7.6434832, 112.6944984],
            ],
        ],
    ];

    public function run(): void
    {
        $this->ensureRoles();

        $admin = $this->ensurePreservedAdmin();
        $pelapor = $this->ensurePreservedPelapor($admin);

        // 1. Bersihkan seluruh data dummy operasional
        $this->cleanDummyData([$admin->id, $pelapor->id]);

        // 2. Seed 4 Master Shift (Weekday & Weekend)
        $shifts = $this->seedShifts();

        // 3. Seed 4 Gedung, 4 Area Ruangan, dan 77 Ruangan (beserta QR Code & GPS bersih)
        $buildingMap = $this->seedBuildingsAndRooms($admin, $shifts);

        // 4. Seed 4 Akun Supervisi (S1–S4)
        $this->seedSupervisors($admin);

        // 5. Seed 8 Akun OB (4 Tetap, 3 Outsourcing, 1 Harian F111) + penugasan awal
        $this->seedObStaff($admin, $buildingMap, $shifts);

        $this->command?->info('OfficialWidatraSeeder selesai: 4 Gedung, 4 Area, 77 Ruangan, 4 Shift, 4 Supervisi, 8 OB (password default: "password").');
    }

    private function ensureRoles(): void
    {
        foreach (RoleEnum::cases() as $roleEnum) {
            Role::firstOrCreate(
                ['name' => $roleEnum->value],
                ['description' => 'Role ' . strtoupper($roleEnum->value)]
            );
        }
    }

    private function ensurePreservedAdmin(): User
    {
        $admin = User::withTrashed()->where('email', 'admin@cams.com')->first();
        if (!$admin) {
            $admin = User::create([
                'username' => 'admin',
                'email' => 'admin@cams.com',
                'password' => Hash::make('AdminPass123!', ['rounds' => 12]),
                'full_name' => 'System Admin',
                'is_active' => true,
                'employment_type' => 'tetap',
            ]);
        } elseif ($admin->trashed()) {
            $admin->restore();
        }
        $admin->update(['is_active' => true]);

        $adminRole = Role::where('name', RoleEnum::ADMIN->value)->firstOrFail();
        UserRole::firstOrCreate(
            ['user_id' => $admin->id, 'role_id' => $adminRole->id],
            ['assigned_by' => $admin->id]
        );

        return $admin;
    }

    private function ensurePreservedPelapor(User $admin): User
    {
        $pelapor = User::withTrashed()->where('email', 'pelapor@cams.com')->first();
        if (!$pelapor) {
            $pelapor = User::create([
                'username' => 'pelapor',
                'email' => 'pelapor@cams.com',
                'password' => Hash::make('Pass123', ['rounds' => 12]),
                'full_name' => 'Pelapor Fasilitas',
                'is_active' => true,
                'employment_type' => 'tetap',
            ]);
        } elseif ($pelapor->trashed()) {
            $pelapor->restore();
        }
        $pelapor->update(['is_active' => true]);

        $guestRole = Role::where('name', RoleEnum::GUEST->value)->firstOrFail();
        UserRole::firstOrCreate(
            ['user_id' => $pelapor->id, 'role_id' => $guestRole->id],
            ['assigned_by' => $admin->id]
        );

        return $pelapor;
    }

    private function cleanDummyData(array $preservedUserIds): void
    {
        Schema::disableForeignKeyConstraints();

        $tablesToClear = [
            'verification_sla_ratings',
            'verifications',
            'submission_materials',
            'submission_redirects',
            'checklist_results',
            'checklist_submissions',
            'tasks',
            'schedules',
            'cs_assignments',
            'adhoc_tasks',
            'room_asset_audit_items',
            'room_asset_audits',
            'room_assets',
            'room_pic_histories',
            'findings',
            'notifications',
            'verifier_duty_logs',
            'building_shifts',
            'rooms',
            'room_areas',
            'buildings',
            'shifts',
            'personal_access_tokens',
        ];

        foreach ($tablesToClear as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }

        // Hapus seluruh user selain admin & pelapor (termasuk soft-deleted)
        UserRole::whereNotIn('user_id', $preservedUserIds)->delete();
        User::withTrashed()->whereNotIn('id', $preservedUserIds)->forceDelete();

        Schema::enableForeignKeyConstraints();
    }

    /**
     * @return array<string, Shift>
     */
    private function seedShifts(): array
    {
        $defs = [
            ['kode_shift' => 'P-WD', 'nama_shift' => 'Shift 1 Pagi (Sen–Jum)', 'jam_mulai' => '06:00:00', 'jam_selesai' => '14:00:00'],
            ['kode_shift' => 'S-WD', 'nama_shift' => 'Shift 2 Siang (Sen–Jum)', 'jam_mulai' => '14:00:00', 'jam_selesai' => '22:00:00'],
            ['kode_shift' => 'P-WE', 'nama_shift' => 'Shift 1 Pagi (Sab–Min)', 'jam_mulai' => '06:00:00', 'jam_selesai' => '11:30:00'],
            ['kode_shift' => 'S-WE', 'nama_shift' => 'Shift 2 Siang (Sab–Min)', 'jam_mulai' => '14:00:00', 'jam_selesai' => '19:30:00'],
        ];

        $shifts = [];
        foreach ($defs as $def) {
            $shifts[$def['kode_shift']] = Shift::create(array_merge($def, [
                'is_overnight' => false,
                'is_active' => true,
            ]));
        }

        return $shifts;
    }

    /**
     * @param array<string, Shift> $shifts
     * @return array<string, Building>
     */
    private function seedBuildingsAndRooms(User $admin, array $shifts): array
    {
        $qrService = resolve(QrCodeService::class);
        $shiftIds = array_map(fn (Shift $s) => $s->id, $shifts);
        $buildingMap = [];

        foreach (self::BUILDINGS as $idx => $bData) {
            $lats = array_column($bData['rooms'], 2);
            $lngs = array_column($bData['rooms'], 3);
            $avgLat = round(array_sum($lats) / count($lats), 7);
            $avgLng = round(array_sum($lngs) / count($lngs), 7);

            $building = Building::create([
                'kode_gedung' => $bData['code'],
                'nama_gedung' => $bData['name'],
                'alamat' => 'PT Widatra Bhakti - Pandaan',
                'latitude' => $avgLat,
                'longitude' => $avgLng,
                'radius_meter' => $bData['radius_meter'],
                'is_active' => true,
                'created_by' => $admin->id,
            ]);

            $building->shifts()->sync($shiftIds);
            $buildingMap[$bData['code']] = $building;

            $area = RoomArea::create([
                'nomor' => $bData['area_nomor'],
                'nama_area' => $bData['area_name'],
                'urutan' => $idx + 1,
                'is_active' => true,
            ]);

            foreach ($bData['rooms'] as $rIdx => [$kode, $nama, $lat, $lng]) {
                $roomId = (string) Str::uuid();
                $token = (string) Str::uuid();
                $qrBinary = $qrService->generate($roomId, $token, $building->id, $kode, $nama);

                Room::create([
                    'id' => $roomId,
                    'building_id' => $building->id,
                    'room_area_id' => $area->id,
                    'urutan_area' => $rIdx + 1,
                    'kode_ruangan' => $kode,
                    'nama_ruangan' => $nama,
                    'lantai' => null,
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'radius_meter' => 30,
                    'qr_code_token' => $token,
                    'qr_code_image' => $qrBinary,
                    'is_active' => true,
                ]);
            }
        }

        return $buildingMap;
    }

    private function seedSupervisors(User $admin): void
    {
        $role = Role::where('name', RoleEnum::SUPERVISOR->value)->firstOrFail();

        $supervisors = [
            [
                'nip' => '192',
                'username' => 'kusnan',
                'email' => 'kusnan@cams.com',
                'full_name' => 'Kusnan Suhudi',
                'supervisor_level' => SupervisorLevelEnum::SUPERVISI_1->value,
                'is_on_duty' => true,
            ],
            [
                'nip' => '394',
                'username' => 'winaryo',
                'email' => 'winaryo@cams.com',
                'full_name' => 'Winaryo',
                'supervisor_level' => SupervisorLevelEnum::SUPERVISI_2->value,
                'is_on_duty' => true,
            ],
            [
                'nip' => '879',
                'username' => 'denny',
                'email' => 'denny@cams.com',
                'full_name' => 'Denny Herlambang',
                'supervisor_level' => SupervisorLevelEnum::SUPERVISI_3->value,
                'is_on_duty' => true,
            ],
            [
                'nip' => '1192',
                'username' => 'melodi',
                'email' => 'melodi@cams.com',
                'full_name' => 'Melodi Bella Astria',
                'supervisor_level' => SupervisorLevelEnum::SUPERVISI_4->value,
                'is_on_duty' => true,
            ],
        ];

        $hashedPassword = Hash::make(self::DEFAULT_PASSWORD, ['rounds' => 12]);

        foreach ($supervisors as $data) {
            $user = User::create([
                'nip' => $data['nip'],
                'username' => $data['username'],
                'email' => $data['email'],
                'password' => $hashedPassword,
                'full_name' => $data['full_name'],
                'is_active' => true,
                'employment_type' => 'tetap',
                'supervisor_level' => $data['supervisor_level'],
                'is_on_duty' => $data['is_on_duty'],
            ]);

            UserRole::create([
                'user_id' => $user->id,
                'role_id' => $role->id,
                'assigned_by' => $admin->id,
            ]);
        }
    }

    /**
     * @param array<string, Building> $buildingMap
     * @param array<string, Shift> $shifts
     */
    private function seedObStaff(User $admin, array $buildingMap, array $shifts): void
    {
        $role = Role::where('name', RoleEnum::CS->value)->firstOrFail();
        $hashedPassword = Hash::make(self::DEFAULT_PASSWORD, ['rounds' => 12]);

        $staff = [
            // Tetap (4)
            ['nip' => '131',   'username' => 'sarmin',      'email' => 'sarmin@cams.com',      'full_name' => 'Sarmin Gunawan', 'type' => 'tetap',       'building' => 'GD-C', 'shift' => 'P-WD'],
            ['nip' => '141',   'username' => 'dwi',         'email' => 'dwi@cams.com',         'full_name' => 'Dwi Widiarman',  'type' => 'tetap',       'building' => 'GD-C', 'shift' => 'S-WD'],
            ['nip' => '162',   'username' => 'pitono',      'email' => 'pitono@cams.com',      'full_name' => 'Pitono',         'type' => 'tetap',       'building' => 'GD-D', 'shift' => 'P-WD'],
            ['nip' => '696',   'username' => 'fatkhur',     'email' => 'fatkhur@cams.com',     'full_name' => 'Fatkhur Rozi',   'type' => 'tetap',       'building' => 'GD-C', 'shift' => 'P-WD'],
            // Outsourcing (3)
            ['nip' => '73324', 'username' => 'nadif',       'email' => 'nadif@cams.com',       'full_name' => 'Muhammad Nadif', 'type' => 'outsourcing', 'building' => 'GD-A', 'shift' => 'P-WD'],
            ['nip' => '73325', 'username' => 'dhori',       'email' => 'dhori@cams.com',       'full_name' => 'M. Dhori Yahya', 'type' => 'outsourcing', 'building' => 'GD-A', 'shift' => 'S-WD'],
            ['nip' => '73334', 'username' => 'lipinarko',   'email' => 'lipinarko@cams.com',   'full_name' => 'Lipinarko',      'type' => 'outsourcing', 'building' => 'GD-B', 'shift' => 'S-WD'],
            // Harian / Tidak Terikat (1) - bebas shift tetap, dikontrol lewat status Aktif/Non-aktif
            ['nip' => 'F111',  'username' => 'nur.hidayat', 'email' => 'nur.hidayat@cams.com', 'full_name' => 'Nur Hidayat',    'type' => 'harian',      'building' => null,   'shift' => null],
        ];

        $startDate = '2026-12-01';
        $endDate = '2026-12-31';

        foreach ($staff as $s) {
            $user = User::create([
                'nip' => $s['nip'],
                'username' => $s['username'],
                'email' => $s['email'],
                'password' => $hashedPassword,
                'full_name' => $s['full_name'],
                'is_active' => true,
                'employment_type' => $s['type'],
            ]);

            UserRole::create([
                'user_id' => $user->id,
                'role_id' => $role->id,
                'assigned_by' => $admin->id,
            ]);

            if ($s['building'] && $s['shift']) {
                CsAssignment::create([
                    'cs_user_id' => $user->id,
                    'building_id' => $buildingMap[$s['building']]->id,
                    'shift_id' => $shifts[$s['shift']]->id,
                    'tanggal_mulai' => $startDate,
                    'tanggal_selesai' => $endDate,
                    'created_by' => $admin->id,
                ]);
            }
        }
    }
}
