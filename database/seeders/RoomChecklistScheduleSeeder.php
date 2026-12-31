<?php

namespace Database\Seeders;

use App\Enums\FrequencyEnum;
use App\Models\ChecklistItem;
use App\Models\ChecklistTemplate;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Shift;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Memetakan seluruh 77 ruangan ke 4 Template Checklist yang sudah ada,
 * memastikan setiap item template memiliki record di `checklist_items`,
 * dan membuat jadwal harian aktif untuk 4 shift (P-WD, S-WD, P-WE, S-WE).
 * Aman dijalankan berulang (idempotent).
 */
class RoomChecklistScheduleSeeder extends Seeder
{
    public function run(): void
    {
        $templates = ChecklistTemplate::with('items')->get()->keyBy('nama_template');

        $tplOffice = $templates->get('SOP Kebersihan Area Kantor & Koridor');
        $tplSanitasi = $templates->get('SOP Sanitasi & Higienitas Toilet & Pantry');
        $tplLab = $templates->get('SOP Sterilisasi Cleanroom & Laboratorium');
        $tplToilet = $templates->get('R Toilet') ?? $tplSanitasi;

        if (!$tplOffice || !$tplSanitasi || !$tplLab) {
            $this->command?->warn('Template checklist dasar belum lengkap. Seeder dibatalkan.');
            return;
        }

        $shifts = Shift::where('is_active', true)
            ->whereIn('kode_shift', ['P-WD', 'S-WD', 'P-WE', 'S-WE'])
            ->get()
            ->keyBy('kode_shift');

        if ($shifts->isEmpty()) {
            $this->command?->warn('Master shift P-WD/S-WD/P-WE/S-WE belum tersedia. Jalankan OfficialWidatraSeeder lebih dulu.');
            return;
        }

        // Pastikan setiap item pada template terdaftar di tabel checklist_items
        $templateItemCache = [];
        foreach ([$tplOffice, $tplSanitasi, $tplLab, $tplToilet] as $tpl) {
            if (isset($templateItemCache[$tpl->id])) {
                continue;
            }
            $mappedItems = [];
            foreach ($tpl->items as $idx => $tplItem) {
                $existing = ChecklistItem::whereRaw('LOWER(TRIM(nama_item)) = ?', [mb_strtolower(trim($tplItem->nama_item))])->first();
                if (!$existing) {
                    $existing = ChecklistItem::create([
                        'nama_item' => trim($tplItem->nama_item),
                        'kategori' => $tpl->nama_template,
                        'is_active' => true,
                    ]);
                }

                $freq = FrequencyEnum::tryFrom((string) $tplItem->frekuensi) ?? FrequencyEnum::HARIAN;
                $mappedItems[] = [
                    'checklist_item_id' => $existing->id,
                    'frekuensi' => $freq,
                    'hari_minggu' => $tplItem->hari_minggu,
                    'tanggal_bulan' => $tplItem->tanggal_bulan,
                    'urutan' => $idx + 1,
                ];
            }
            $templateItemCache[$tpl->id] = $mappedItems;
        }

        $rooms = Room::with('building')->where('is_active', true)->get();
        $mappedCount = 0;
        $createdSchedules = 0;

        foreach ($rooms as $room) {
            $nameLower = mb_strtolower($room->nama_ruangan);
            $buildingCode = $room->building?->kode_gedung;

            if ($buildingCode === 'GD-D') {
                $template = $tplLab;
            } elseif (str_contains($nameLower, 'toilet')) {
                $template = $tplToilet;
            } elseif (
                str_contains($nameLower, 'pantry') ||
                str_contains($nameLower, 'kantin') ||
                str_contains($nameLower, 'pencucian') ||
                str_contains($nameLower, 'musholla') ||
                str_contains($nameLower, 'masjid')
            ) {
                $template = $tplSanitasi;
            } else {
                $template = $tplOffice;
            }

            if ($room->checklist_template_id !== $template->id) {
                $room->update(['checklist_template_id' => $template->id]);
            }
            $mappedCount++;

            $items = $templateItemCache[$template->id] ?? [];
            if (empty($items)) {
                continue;
            }

            foreach ($shifts as $shift) {
                foreach ($items as $itemData) {
                    $schedule = Schedule::firstOrCreate(
                        [
                            'room_id' => $room->id,
                            'checklist_item_id' => $itemData['checklist_item_id'],
                            'shift_id' => $shift->id,
                        ],
                        [
                            'frekuensi' => $itemData['frekuensi'],
                            'hari_minggu' => $itemData['hari_minggu'],
                            'tanggal_bulan' => $itemData['tanggal_bulan'],
                            'target_jam_mulai' => $shift->jam_mulai,
                            'target_jam_selesai' => $shift->jam_selesai,
                            'estimasi_durasi_menit' => 15,
                            'urutan' => $itemData['urutan'],
                            'is_active' => true,
                        ]
                    );

                    if ($schedule->wasRecentlyCreated) {
                        $createdSchedules++;
                    }
                }
            }
        }

        $this->command?->info("RoomChecklistScheduleSeeder selesai: {$mappedCount} ruangan dipetakan ke template, {$createdSchedules} jadwal harian baru dibuat.");
    }
}
