<?php

namespace Tests\Feature;

use App\Enums\FrequencyEnum;
use App\Enums\RoleEnum;
use App\Enums\SubmissionStatusEnum;
use App\Enums\SupervisorLevelEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\VerificationStageEnum;
use App\Models\Building;
use App\Models\ChecklistItem;
use App\Models\ChecklistSubmission;
use App\Models\Role;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Task;
use App\Models\User;
use App\Services\VerificationWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WidatraOfficialWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $s1;
    private User $s2;
    private User $s3;
    private User $s4;
    private User $regularCs;
    private User $dailyOb;
    private ChecklistSubmission $submission;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        foreach (RoleEnum::cases() as $role) {
            Role::create(['name' => $role->value, 'description' => $role->value]);
        }

        $this->admin = $this->makeUser('admin', 'admin@cams.com', '000', RoleEnum::ADMIN);
        $this->s1 = $this->makeUser('kusnan', 'kusnan@cams.com', '192', RoleEnum::SUPERVISOR, SupervisorLevelEnum::SUPERVISI_1->value, 'tetap', true);
        $this->s2 = $this->makeUser('winaryo', 'winaryo@cams.com', '394', RoleEnum::SUPERVISOR, SupervisorLevelEnum::SUPERVISI_2->value);
        $this->s3 = $this->makeUser('denny', 'denny@cams.com', '879', RoleEnum::SUPERVISOR, SupervisorLevelEnum::SUPERVISI_3->value);
        $this->s4 = $this->makeUser('melodi', 'melodi@cams.com', '1192', RoleEnum::SUPERVISOR, SupervisorLevelEnum::SUPERVISI_4->value);

        $this->regularCs = $this->makeUser('nadif', 'nadif@cams.com', '73324', RoleEnum::CS, null, 'outsourcing');
        $this->dailyOb = $this->makeUser('nur.hidayat', 'nur.hidayat@cams.com', 'F111', RoleEnum::CS, null, 'harian');

        $shift = Shift::create([
            'kode_shift' => 'P-WD',
            'nama_shift' => 'Shift 1 Pagi',
            'jam_mulai' => '06:00:00',
            'jam_selesai' => '14:00:00',
            'is_overnight' => false,
            'is_active' => true,
        ]);

        $building = Building::create([
            'kode_gedung' => 'GD-A',
            'nama_gedung' => 'GEDUNG A (OFFICE)',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $room = Room::create([
            'building_id' => $building->id,
            'kode_ruangan' => 'A.1',
            'nama_ruangan' => 'Lobby',
            'latitude' => -7.6452028,
            'longitude' => 112.6934419,
            'radius_meter' => 30,
            'is_active' => true,
        ]);

        $item = ChecklistItem::create([
            'kode_item' => 'CHK-01',
            'nama_item' => 'Sapu & Pel Lantai',
            'kategori' => 'Kebersihan',
            'deskripsi_sop' => 'Sapu lalu pel dengan cairan disinfektan.',
            'is_active' => true,
        ]);

        $schedule = Schedule::create([
            'room_id' => $room->id,
            'checklist_item_id' => $item->id,
            'shift_id' => $shift->id,
            'frekuensi' => FrequencyEnum::HARIAN,
            'target_jam_mulai' => '06:00:00',
            'target_jam_selesai' => '14:00:00',
            'estimasi_durasi_menit' => 30,
            'urutan' => 1,
            'is_active' => true,
        ]);

        $task = Task::create([
            'schedule_id' => $schedule->id,
            'room_id' => $room->id,
            'shift_id' => $shift->id,
            'cs_user_id' => $this->regularCs->id,
            'tanggal_task' => today()->toDateString(),
            'target_jam_mulai' => '06:00:00',
            'target_jam_selesai' => '14:00:00',
            'due_datetime' => now()->addHours(4),
            'status' => TaskStatusEnum::WAITING_VERIFICATION,
        ]);

        $this->submission = ChecklistSubmission::create([
            'task_id' => $task->id,
            'cs_user_id' => $this->regularCs->id,
            'submitted_at' => now(),
            'scan_token_used' => 'test-scan-token',
            'status' => SubmissionStatusEnum::SUBMITTED,
        ]);

        app(VerificationWorkflowService::class)->routeSubmission($this->submission, false);
    }

    private function makeUser(
        string $username,
        string $email,
        string $nip,
        RoleEnum $role,
        ?string $level = null,
        string $type = 'tetap',
        bool $onDuty = true
    ): User {
        $user = User::create([
            'username' => $username,
            'nip' => $nip,
            'email' => $email,
            'password' => Hash::make('password'),
            'full_name' => ucfirst($username),
            'is_active' => true,
            'supervisor_level' => $level,
            'is_on_duty' => $onDuty,
            'employment_type' => $type,
        ]);

        $roleModel = Role::where('name', $role->value)->firstOrFail();
        $user->userRoles()->create([
            'role_id' => $roleModel->id,
            'assigned_by' => $user->id,
        ]);

        return $user;
    }

    public function test_four_stage_approval_flow_and_only_s1_requires_onsite_photo(): void
    {
        // S2 cannot approve while still in S1
        $this->actingAs($this->s2, 'sanctum')
            ->postJson("/api/v1/verifications/{$this->submission->id}/approve")
            ->assertStatus(403);

        // S1 without foto_inspeksi -> 422
        $this->actingAs($this->s1, 'sanctum')
            ->postJson("/api/v1/verifications/{$this->submission->id}/approve", ['notes' => 'Cek'])
            ->assertStatus(422);

        // S1 with foto_inspeksi -> moves to pending_supervisi_2
        $photo = UploadedFile::fake()->image('inspeksi.jpg', 600, 600);
        $this->actingAs($this->s1, 'sanctum')
            ->post("/api/v1/verifications/{$this->submission->id}/approve", [
                'foto_inspeksi' => $photo,
                'notes' => 'Bersih sesuai SOP',
            ], ['Accept' => 'application/json'])
            ->assertStatus(200)
            ->assertJsonPath('data.workflow.stage', VerificationStageEnum::PENDING_SUPERVISI_2->value);

        // S2 approves from room (no photo) -> moves to pending_supervisi_3
        $this->actingAs($this->s2, 'sanctum')
            ->postJson("/api/v1/verifications/{$this->submission->id}/approve", ['notes' => 'OK S2'])
            ->assertStatus(200)
            ->assertJsonPath('data.workflow.stage', VerificationStageEnum::PENDING_SUPERVISI_3->value);

        // S3 (Denny) approves from room (no photo) -> moves to pending_final_approval
        $this->actingAs($this->s3, 'sanctum')
            ->postJson("/api/v1/verifications/{$this->submission->id}/approve", ['notes' => 'OK S3'])
            ->assertStatus(200)
            ->assertJsonPath('data.workflow.stage', VerificationStageEnum::PENDING_FINAL_APPROVAL->value);

        // S4 (Melodi) approves from room (no photo) -> completed!
        $this->actingAs($this->s4, 'sanctum')
            ->postJson("/api/v1/verifications/{$this->submission->id}/approve", ['notes' => 'OK Final S4'])
            ->assertStatus(200)
            ->assertJsonPath('data.workflow.stage', VerificationStageEnum::COMPLETED->value);

        $this->submission->refresh();
        $this->assertSame(SubmissionStatusEnum::APPROVED, $this->submission->status);
        $this->assertNotNull($this->submission->verified_by);
        $this->assertNotNull($this->submission->supervisi_2_approved_by);
        $this->assertNotNull($this->submission->supervisi_3_approved_by);
        $this->assertNotNull($this->submission->final_approved_by);
    }

    public function test_s1_off_duty_redirects_to_s2_without_onsite_requirement(): void
    {
        $this->actingAs($this->s2, 'sanctum')
            ->patchJson('/api/v1/verifications/verifier-duty', [
                'is_on_duty' => false,
                'reason' => 'Izin lapangan',
            ])
            ->assertStatus(200);

        $this->submission->refresh();
        $this->assertSame($this->s2->id, $this->submission->verifier_id);

        // S2 approves redirected report from room (NO photo required!) -> advances to S3
        $this->actingAs($this->s2, 'sanctum')
            ->postJson("/api/v1/verifications/{$this->submission->id}/approve", ['notes' => 'Backup S2'])
            ->assertStatus(200)
            ->assertJsonPath('data.workflow.stage', VerificationStageEnum::PENDING_SUPERVISI_3->value);
    }

    public function test_daily_worker_bypasses_shift_block_and_can_be_toggled(): void
    {
        // Regular CS without assignment is blocked (403)
        $this->actingAs($this->regularCs, 'sanctum')
            ->getJson('/api/v1/tasks/my-tasks')
            ->assertStatus(403);

        // Daily worker (Nur Hidayat F111) bypasses shift middleware while active
        $this->actingAs($this->dailyOb, 'sanctum')
            ->getJson('/api/v1/tasks/my-tasks')
            ->assertStatus(200);

        // Toggle Nur Hidayat inactive via admin
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/users/{$this->dailyOb->id}/toggle-status")
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);
    }

    public function test_admin_can_bypass_approve_all_four_stages_without_onsite_photo(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/verifications/{$this->submission->id}/approve", ['notes' => 'Trial Admin S1'])
            ->assertStatus(200)
            ->assertJsonPath('data.workflow.stage', VerificationStageEnum::PENDING_SUPERVISI_2->value);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/verifications/{$this->submission->id}/approve", ['notes' => 'Trial Admin S2'])
            ->assertStatus(200)
            ->assertJsonPath('data.workflow.stage', VerificationStageEnum::PENDING_SUPERVISI_3->value);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/verifications/{$this->submission->id}/approve", ['notes' => 'Trial Admin S3'])
            ->assertStatus(200)
            ->assertJsonPath('data.workflow.stage', VerificationStageEnum::PENDING_FINAL_APPROVAL->value);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/verifications/{$this->submission->id}/approve", ['notes' => 'Trial Admin S4'])
            ->assertStatus(200)
            ->assertJsonPath('data.workflow.stage', VerificationStageEnum::COMPLETED->value);
    }
}
