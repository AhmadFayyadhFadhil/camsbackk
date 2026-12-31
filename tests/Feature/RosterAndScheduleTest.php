<?php

namespace Tests\Feature;

use App\Enums\FrequencyEnum;
use App\Enums\RoleEnum;
use App\Helpers\ShiftValidatorHelper;
use App\Models\Building;
use App\Models\ChecklistItem;
use App\Models\CsRoster;
use App\Models\Role;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskGeneratorService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RosterAndScheduleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $csPagi;
    private User $csOff;
    private Building $building;
    private Shift $pWd;
    private Shift $pWe;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (RoleEnum::cases() as $r) {
            Role::create(['name' => $r->value, 'description' => $r->value]);
        }

        $this->admin = $this->makeUser('admin', 'admin@cams.com', '000', RoleEnum::ADMIN);
        $this->csPagi = $this->makeUser('nadif', 'nadif@cams.com', '73324', RoleEnum::CS);
        $this->csOff = $this->makeUser('dhori', 'dhori@cams.com', '73325', RoleEnum::CS);

        $this->pWd = Shift::create(['kode_shift' => 'P-WD', 'nama_shift' => 'Shift 1 Pagi WD', 'jam_mulai' => '06:00:00', 'jam_selesai' => '14:00:00', 'is_overnight' => false, 'is_active' => true]);
        $this->pWe = Shift::create(['kode_shift' => 'P-WE', 'nama_shift' => 'Shift 1 Pagi WE', 'jam_mulai' => '06:00:00', 'jam_selesai' => '11:30:00', 'is_overnight' => false, 'is_active' => true]);

        $this->building = Building::create(['kode_gedung' => 'GD-A', 'nama_gedung' => 'GEDUNG A (OFFICE)', 'is_active' => true, 'created_by' => $this->admin->id]);
        $this->building->shifts()->sync([$this->pWd->id, $this->pWe->id]);

        $room = Room::create(['building_id' => $this->building->id, 'kode_ruangan' => 'A.1', 'nama_ruangan' => 'Lobby', 'is_active' => true]);
        $item = ChecklistItem::create(['kode_item' => 'C-1', 'nama_item' => 'Sapu Lantai', 'kategori' => 'Kebersihan', 'deskripsi_sop' => 'Sapu bersih', 'is_active' => true]);

        Schedule::create(['room_id' => $room->id, 'checklist_item_id' => $item->id, 'shift_id' => $this->pWd->id, 'frekuensi' => FrequencyEnum::HARIAN, 'target_jam_mulai' => '06:00:00', 'target_jam_selesai' => '14:00:00', 'is_active' => true]);
        Schedule::create(['room_id' => $room->id, 'checklist_item_id' => $item->id, 'shift_id' => $this->pWe->id, 'frekuensi' => FrequencyEnum::HARIAN, 'target_jam_mulai' => '06:00:00', 'target_jam_selesai' => '11:30:00', 'is_active' => true]);
    }

    private function makeUser(string $username, string $email, string $nip, RoleEnum $role): User
    {
        $u = User::create([
            'username' => $username,
            'nip' => $nip,
            'email' => $email,
            'password' => Hash::make('password'),
            'full_name' => ucfirst($username),
            'is_active' => true,
            'employment_type' => 'tetap',
        ]);
        $u->userRoles()->create(['role_id' => Role::where('name', $role->value)->first()->id, 'assigned_by' => $u->id]);
        return $u;
    }

    public function test_shift_validator_separates_weekday_and_weekend(): void
    {
        $wednesday = Carbon::parse('2026-12-30 12:30:00', 'Asia/Jakarta');
        $sunday = Carbon::parse('2026-12-27 12:30:00', 'Asia/Jakarta');

        $this->assertSame('P-WD', ShiftValidatorHelper::getCurrentShift($wednesday)?->kode_shift);
        $this->assertNull(ShiftValidatorHelper::getCurrentShift($sunday)); // Sunday 12:30 is after P-WE (11:30) + 30m buffer!
        $this->assertSame('P-WE', ShiftValidatorHelper::resolveShiftForCode('P', '2026-12-27')?->kode_shift);
    }

    public function test_task_generator_respects_weekday_weekend_and_roster(): void
    {
        $date = Carbon::parse('2026-12-30', 'Asia/Jakarta'); // Wednesday (WD)
        CsRoster::create(['cs_user_id' => $this->csOff->id, 'tanggal' => '2026-12-30', 'shift_code' => 'X', 'building_id' => $this->building->id]);
        CsRoster::create(['cs_user_id' => $this->csPagi->id, 'tanggal' => '2026-12-30', 'shift_code' => 'P', 'building_id' => $this->building->id]);

        $res = app(TaskGeneratorService::class)->generateForDate($date);
        $this->assertSame(1, $res['generated']); // Only P-WD, NOT P-WE!

        $task = Task::first();
        $this->assertSame($this->pWd->id, $task->shift_id);
        $this->assertSame($this->csPagi->id, $task->cs_user_id); // Assigned to P, skipped X!
    }

    public function test_roster_api_index_and_upsert_cell(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/cs-rosters/cell', [
                'cs_user_id' => $this->csPagi->id,
                'tanggal' => '2026-12-25',
                'shift_code' => 'HR',
                'building_id' => $this->building->id,
                'catatan' => 'Hari Raya Natal',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.shift_code', 'HR');

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/cs-rosters?month=2026-12')
            ->assertStatus(200)
            ->assertJsonPath('data.daily_totals.25.HR', 1);
    }
}
