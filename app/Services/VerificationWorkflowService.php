<?php

namespace App\Services;

use App\Enums\RoleEnum;
use App\Enums\SubmissionStatusEnum;
use App\Enums\SupervisorLevelEnum;
use App\Enums\VerificationStageEnum;
use App\Helpers\SettingHelper;
use App\Models\ChecklistSubmission;
use App\Models\SubmissionRedirect;
use App\Models\User;
use App\Models\VerifierDutyLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Inti workflow verifikasi Checklist Harian Cleaning Service (4 Jenjang Approver):
 *
 *   CS submit
 *     -> Supervisi 1: Kusnan Suhudi (NIP. 192) — WAJIB cek fisik lokasi (GPS + foto inspeksi)
 *     -> Supervisi 2: Winaryo (NIP. 394)       — approve dari ruangan (juga backup bila S1 off / overdue)
 *     -> Supervisi 3: Denny Herlambang (NIP. 879) — approve dari ruangan
 *     -> Supervisi 4: Melodi Bella Astria (NIP. 1192) — approver akhir dari ruangan -> Selesai
 *
 * Bila Supervisi 1 (Kusnan) tidak bertugas atau melewati SLA (24 jam kalender),
 * laporan otomatis dialihkan ke Supervisi 2 (Winaryo), tanpa wajib cek lokasi.
 */
class VerificationWorkflowService
{
    public const ACTION_VERIFY = 'verify';               // Tahap 1 (S1 Kusnan, atau backup S2 Winaryo)
    public const ACTION_APPROVE_S2 = 'approve_s2';       // Tahap 2 (S2 Winaryo, dari ruangan)
    public const ACTION_APPROVE_S3 = 'approve_s3';       // Tahap 3 (S3 Denny, dari ruangan)
    public const ACTION_FINAL_APPROVE = 'final_approve'; // Tahap 4 (S4 Melodi, approver akhir dari ruangan)

    // ------------------------------------------------------------------
    // Konfigurasi & identitas
    // ------------------------------------------------------------------

    public static function slaHours(): int
    {
        $hours = (int) SettingHelper::get('verification_sla_hours', config('cams.verification.sla_hours', 24));
        return max(1, $hours);
    }

    public function deadlineFor(Carbon $submittedAt): Carbon
    {
        return $submittedAt->copy()->addHours(self::slaHours());
    }

    private function userByLevel(SupervisorLevelEnum $level): ?User
    {
        return User::query()
            ->where('is_active', true)
            ->where('supervisor_level', $level->value)
            ->whereHas('roles', fn ($q) => $q->where('name', RoleEnum::SUPERVISOR->value))
            ->orderBy('created_at')
            ->first();
    }

    /** Supervisi 1 (Kusnan Suhudi) — wajib cek lokasi. */
    public function supervisi1(): ?User
    {
        return $this->userByLevel(SupervisorLevelEnum::SUPERVISI_1);
    }

    /** Supervisi 2 (Winaryo) — approve dari ruangan & backup S1. */
    public function supervisi2(): ?User
    {
        return $this->userByLevel(SupervisorLevelEnum::SUPERVISI_2);
    }

    /** Supervisi 3 (Denny Herlambang) — approve dari ruangan. */
    public function supervisi3(): ?User
    {
        return $this->userByLevel(SupervisorLevelEnum::SUPERVISI_3);
    }

    /** Supervisi 4 (Melodi Bella Astria) — approver akhir dari ruangan. */
    public function supervisi4(): ?User
    {
        return $this->userByLevel(SupervisorLevelEnum::SUPERVISI_4);
    }

    /** Alias kompatibilitas: Supervisi 1 (verifikator lapangan). */
    public function verifier(): ?User
    {
        return $this->supervisi1();
    }

    /** Alias kompatibilitas: backup pengalihan S1 adalah S2 (Winaryo). */
    public function head(): ?User
    {
        return $this->supervisi2() ?? $this->supervisi4();
    }

    public function isOnDuty(?User $verifier): bool
    {
        return $verifier !== null && $verifier->is_active && $verifier->is_on_duty;
    }

    // ------------------------------------------------------------------
    // Routing laporan baru / kirim ulang
    // ------------------------------------------------------------------

    public function routeSubmission(ChecklistSubmission $submission, bool $notify = true): void
    {
        $s1 = $this->supervisi1();
        $backup = $this->supervisi2();

        $submittedAt = $submission->submitted_at ?? now();
        $base = [
            'verification_stage' => VerificationStageEnum::PENDING_VERIFICATION->value,
            'verification_deadline_at' => $this->deadlineFor($submittedAt),
            'verified_at' => null,
            'verified_by' => null,
            'supervisi_2_approved_at' => null,
            'supervisi_2_approved_by' => null,
            'supervisi_3_approved_at' => null,
            'supervisi_3_approved_by' => null,
            'final_approved_at' => null,
            'final_approved_by' => null,
            'redirected_at' => null,
            'redirect_reason' => null,
        ];

        if ($this->isOnDuty($s1)) {
            $submission->update(array_merge($base, ['verifier_id' => $s1->id]));
            if ($notify) {
                $this->notifySubmitted($s1, $submission, false);
            }
            return;
        }

        if ($backup) {
            $reason = $s1 ? SubmissionRedirect::REASON_VERIFIER_OFF : SubmissionRedirect::REASON_VERIFIER_UNAVAILABLE;
            $submission->update(array_merge($base, [
                'verifier_id' => $backup->id,
                'redirected_at' => now(),
                'redirect_reason' => $reason,
            ]));
            SubmissionRedirect::create([
                'submission_id' => $submission->id,
                'from_user_id' => $s1?->id,
                'to_user_id' => $backup->id,
                'reason' => $reason,
                'redirected_by' => null,
                'note' => $s1
                    ? 'Supervisi 1 tidak bertugas saat laporan di-submit; dialihkan ke Supervisi 2.'
                    : 'Supervisi 1 belum terkonfigurasi saat laporan di-submit; dialihkan ke Supervisi 2.',
                'redirected_at' => now(),
            ]);
            if ($notify) {
                $this->notifySubmitted($backup, $submission, true);
            }
            return;
        }

        $submission->update(array_merge($base, ['verifier_id' => null]));
        Log::warning('Workflow verifikasi: Supervisi 1/2 belum dikonfigurasi.', [
            'submission_id' => $submission->id,
        ]);
    }

    public function assignUnrouted(): int
    {
        $count = 0;
        $submissions = ChecklistSubmission::query()
            ->where('status', SubmissionStatusEnum::SUBMITTED)
            ->where(function (Builder $q) {
                $q->whereNull('verification_stage')
                  ->orWhere(function (Builder $q2) {
                      $q2->where('verification_stage', VerificationStageEnum::PENDING_VERIFICATION->value)
                         ->whereNull('verifier_id');
                  });
            })
            ->get();

        foreach ($submissions as $submission) {
            if (!$this->supervisi1() && !$this->supervisi2()) {
                break;
            }
            $this->routeSubmission($submission);
            $count++;
        }

        return $count;
    }

    // ------------------------------------------------------------------
    // Hak akses
    // ------------------------------------------------------------------

    /**
     * Aksi yang boleh dilakukan user pada laporan ini:
     * verify | approve_s2 | approve_s3 | final_approve | null
     */
    public function actionFor(User $user, ChecklistSubmission $submission): ?string
    {
        if ($submission->status !== SubmissionStatusEnum::SUBMITTED) {
            return null;
        }

        $stage = $submission->effectiveStage();

        // Admin memiliki akses bypass pada seluruh tahap verifikasi/approval (untuk kebutuhan trial/darurat)
        if ($user->hasRole(RoleEnum::ADMIN)) {
            return match ($stage) {
                VerificationStageEnum::PENDING_VERIFICATION => self::ACTION_VERIFY,
                VerificationStageEnum::PENDING_SUPERVISI_2 => self::ACTION_APPROVE_S2,
                VerificationStageEnum::PENDING_SUPERVISI_3 => self::ACTION_APPROVE_S3,
                VerificationStageEnum::PENDING_FINAL_APPROVAL => self::ACTION_FINAL_APPROVE,
                default => null,
            };
        }

        return match ($stage) {
            VerificationStageEnum::PENDING_VERIFICATION => (function () use ($user, $submission) {
                if ($user->isSupervisi1()) {
                    return ($submission->verifier_id === null || $submission->verifier_id === $user->id)
                        ? self::ACTION_VERIFY
                        : null;
                }
                if ($user->isSupervisi2() && $submission->verifier_id === $user->id) {
                    return self::ACTION_VERIFY;
                }
                return null;
            })(),
            VerificationStageEnum::PENDING_SUPERVISI_2 => $user->isSupervisi2() ? self::ACTION_APPROVE_S2 : null,
            VerificationStageEnum::PENDING_SUPERVISI_3 => $user->isSupervisi3() ? self::ACTION_APPROVE_S3 : null,
            VerificationStageEnum::PENDING_FINAL_APPROVAL => $user->isSupervisi4() ? self::ACTION_FINAL_APPROVE : null,
            default => null,
        };
    }

    /** Apakah aksi pada laporan ini wajib cek fisik lokasi (GPS & foto inspeksi)? Hanya Supervisi 1. */
    public function requiresOnsiteCheck(User $user, ChecklistSubmission $submission): bool
    {
        $action = $this->actionFor($user, $submission);
        return $action === self::ACTION_VERIFY && $user->isSupervisi1();
    }

    public function canViewQueue(User $user): bool
    {
        return $user->hasRole(RoleEnum::ADMIN) || $user->hasRole(RoleEnum::SUPERVISOR);
    }

    /** Admin, Supervisi 2 (Winaryo), atau Supervisi 4 (Melodi) boleh mengatur status bertugas Supervisi 1. */
    public function canManageVerifierDuty(User $user): bool
    {
        return $user->hasRole(RoleEnum::ADMIN) || $user->isSupervisi2() || $user->isSupervisi4();
    }

    // ------------------------------------------------------------------
    // Antrean
    // ------------------------------------------------------------------

    private function scopePendingVerificationStage(Builder $q): Builder
    {
        return $q->where(function (Builder $s) {
            $s->whereNull('verification_stage')
              ->orWhere('verification_stage', VerificationStageEnum::PENDING_VERIFICATION->value);
        });
    }

    public function pendingQuery(User $user, string $scope = 'mine'): Builder
    {
        $query = ChecklistSubmission::query()->where('status', SubmissionStatusEnum::SUBMITTED);

        if ($scope === 'all' || $user->hasRole(RoleEnum::ADMIN)) {
            return $query;
        }

        if ($user->isSupervisi1()) {
            return $this->scopePendingVerificationStage($query)->where(function (Builder $q) use ($user) {
                $q->whereNull('verifier_id')->orWhere('verifier_id', $user->id);
            });
        }

        if ($user->isSupervisi2()) {
            return $query->where(function (Builder $q) use ($user) {
                $q->where('verification_stage', VerificationStageEnum::PENDING_SUPERVISI_2->value)
                  ->orWhere(function (Builder $q2) use ($user) {
                      $this->scopePendingVerificationStage($q2)->where('verifier_id', $user->id);
                  });
            });
        }

        if ($user->isSupervisi3()) {
            return $query->where('verification_stage', VerificationStageEnum::PENDING_SUPERVISI_3->value);
        }

        if ($user->isSupervisi4()) {
            return $query->where('verification_stage', VerificationStageEnum::PENDING_FINAL_APPROVAL->value);
        }

        return $query->whereRaw('1 = 0');
    }

    // ------------------------------------------------------------------
    // Pengalihan Supervisi 1 -> Supervisi 2 (Winaryo)
    // ------------------------------------------------------------------

    public function redirectToHead(ChecklistSubmission $submission, string $reason, ?User $actor = null, ?string $note = null): bool
    {
        $backup = $this->supervisi2();
        if (!$backup) {
            Log::warning('Pengalihan dibatalkan: Supervisi 2 belum dikonfigurasi.', ['submission_id' => $submission->id]);
            return false;
        }

        return DB::transaction(function () use ($submission, $reason, $actor, $note, $backup) {
            $fresh = ChecklistSubmission::query()->whereKey($submission->id)->lockForUpdate()->first();

            if (!$fresh
                || $fresh->status !== SubmissionStatusEnum::SUBMITTED
                || $fresh->effectiveStage() !== VerificationStageEnum::PENDING_VERIFICATION
                || $fresh->verifier_id === $backup->id) {
                return false;
            }

            $fromId = $fresh->verifier_id;
            $fresh->update([
                'verification_stage' => VerificationStageEnum::PENDING_VERIFICATION->value,
                'verifier_id' => $backup->id,
                'redirected_at' => now(),
                'redirect_reason' => $reason,
            ]);

            SubmissionRedirect::create([
                'submission_id' => $fresh->id,
                'from_user_id' => $fromId,
                'to_user_id' => $backup->id,
                'reason' => $reason,
                'redirected_by' => $actor?->id,
                'note' => $note,
                'redirected_at' => now(),
            ]);

            AuditLogService::log(
                'REDIRECT_SUBMISSION_TO_HEAD',
                'checklist_submissions',
                $fresh->id,
                ['verifier_id' => $fromId],
                ['verifier_id' => $backup->id, 'reason' => $reason, 'note' => $note, 'by' => $actor?->id ?? 'system']
            );

            $fresh->loadMissing(['task.room', 'cs']);
            $roomName = $fresh->task?->room?->nama_ruangan ?? 'Ruangan';
            $reasonLabel = self::reasonLabel($reason);

            NotificationService::send(
                $backup->id,
                'checklist_redirected',
                "Pengalihan Verifikasi Laporan Kebersihan: {$roomName}",
                "Laporan kebersihan ruang {$roomName} dialihkan kepada Anda (Supervisi 2). Alasan: {$reasonLabel}.",
                [
                    'submission_id' => $fresh->id,
                    'room_name' => $roomName,
                    'reason' => $reason,
                ],
                'in_app'
            );

            return true;
        });
    }

    public function redirectOverdue(): int
    {
        $backup = $this->supervisi2();
        if (!$backup) {
            return 0;
        }

        $now = now();
        $legacyCutoff = $now->copy()->subHours(self::slaHours());

        $query = $this->scopePendingVerificationStage(
            ChecklistSubmission::query()->where('status', SubmissionStatusEnum::SUBMITTED)
        )
            ->where(function (Builder $q) use ($backup) {
                $q->whereNull('verifier_id')->orWhere('verifier_id', '!=', $backup->id);
            })
            ->where(function (Builder $q) use ($now, $legacyCutoff) {
                $q->where('verification_deadline_at', '<=', $now)
                  ->orWhere(function (Builder $q2) use ($legacyCutoff) {
                      $q2->whereNull('verification_deadline_at')->where('submitted_at', '<=', $legacyCutoff);
                  });
            });

        $count = 0;
        foreach ($query->get() as $submission) {
            if ($this->redirectToHead(
                $submission,
                SubmissionRedirect::REASON_SLA_OVERDUE,
                null,
                'Melewati SLA verifikasi ' . self::slaHours() . ' jam kalender sejak submit.'
            )) {
                $count++;
            }
        }

        return $count;
    }

    public function redirectPendingForVerifier(User $verifier, ?User $actor, ?string $note = null): int
    {
        $submissions = $this->scopePendingVerificationStage(
            ChecklistSubmission::query()->where('status', SubmissionStatusEnum::SUBMITTED)
        )
            ->where(function (Builder $q) use ($verifier) {
                $q->whereNull('verifier_id')->orWhere('verifier_id', $verifier->id);
            })
            ->get();

        $count = 0;
        foreach ($submissions as $submission) {
            if ($this->redirectToHead($submission, SubmissionRedirect::REASON_VERIFIER_OFF, $actor, $note)) {
                $count++;
            }
        }
        return $count;
    }

    // ------------------------------------------------------------------
    // Status ketersediaan Supervisi 1
    // ------------------------------------------------------------------

    public function setVerifierDuty(User $verifier, bool $onDuty, ?string $reason, User $actor, bool $redirectPending = true): array
    {
        $redirected = 0;

        DB::transaction(function () use ($verifier, $onDuty, $reason, $actor) {
            $old = (bool) $verifier->is_on_duty;
            $verifier->update(['is_on_duty' => $onDuty]);

            VerifierDutyLog::create([
                'user_id' => $verifier->id,
                'is_on_duty' => $onDuty,
                'reason' => $reason,
                'changed_by' => $actor->id,
                'changed_at' => now(),
            ]);

            AuditLogService::log(
                'UPDATE_VERIFIER_DUTY_STATUS',
                'users',
                $verifier->id,
                ['is_on_duty' => $old],
                ['is_on_duty' => $onDuty, 'reason' => $reason]
            );
        });

        if (!$onDuty && $redirectPending) {
            $redirected = $this->redirectPendingForVerifier(
                $verifier,
                $actor,
                $reason ? "Supervisi 1 tidak bertugas: {$reason}" : 'Supervisi 1 diset tidak bertugas.'
            );
        }

        if ($verifier->id !== $actor->id) {
            $statusText = $onDuty ? 'bertugas' : 'tidak bertugas';
            NotificationService::send(
                $verifier->id,
                'checklist_duty_status',
                'Status Ketersediaan Verifikasi Diubah',
                "{$actor->full_name} mengubah status Anda menjadi {$statusText}." . ($reason ? " Alasan: {$reason}" : ''),
                ['is_on_duty' => $onDuty],
                'in_app'
            );
        }

        return ['is_on_duty' => $onDuty, 'redirected' => $redirected];
    }

    // ------------------------------------------------------------------
    // Ringkasan & presentasi
    // ------------------------------------------------------------------

    public static function reasonLabel(?string $reason): ?string
    {
        return match ($reason) {
            SubmissionRedirect::REASON_VERIFIER_OFF => 'Supervisi 1 tidak bertugas',
            SubmissionRedirect::REASON_SLA_OVERDUE => 'Melewati SLA verifikasi ' . self::slaHours() . ' jam kalender',
            SubmissionRedirect::REASON_VERIFIER_UNAVAILABLE => 'Supervisi 1 belum tersedia',
            default => null,
        };
    }

    public static function stageLabel(VerificationStageEnum $stage): string
    {
        return match ($stage) {
            VerificationStageEnum::PENDING_VERIFICATION => 'Menunggu Verifikasi Supervisi 1 (Cek Lokasi)',
            VerificationStageEnum::PENDING_SUPERVISI_2 => 'Menunggu Approval Supervisi 2',
            VerificationStageEnum::PENDING_SUPERVISI_3 => 'Menunggu Approval Supervisi 3',
            VerificationStageEnum::PENDING_FINAL_APPROVAL => 'Menunggu Approval Akhir Supervisi 4',
            VerificationStageEnum::COMPLETED => 'Selesai',
            VerificationStageEnum::REJECTED => 'Dikembalikan ke CS',
        };
    }

    public function describe(ChecklistSubmission $submission, ?User $user = null): array
    {
        $submission->loadMissing([
            'verifier:id,full_name',
            'verifiedByUser:id,full_name',
            'supervisi2Approver:id,full_name',
            'supervisi3Approver:id,full_name',
            'finalApprover:id,full_name',
        ]);

        $stage = $submission->effectiveStage();
        $deadline = $submission->verification_deadline_at
            ?? ($submission->submitted_at ? $this->deadlineFor($submission->submitted_at) : null);
        $isPendingVerification = $submission->status === SubmissionStatusEnum::SUBMITTED
            && $stage === VerificationStageEnum::PENDING_VERIFICATION;

        $lastRedirect = $submission->relationLoaded('redirects')
            ? $submission->redirects->sortByDesc('redirected_at')->first()
            : $submission->redirects()->with(['fromUser:id,full_name', 'toUser:id,full_name', 'actor:id,full_name'])->latest('redirected_at')->first();

        $action = $user ? $this->actionFor($user, $submission) : null;
        $requiresOnsite = $user ? $this->requiresOnsiteCheck($user, $submission) : false;

        $submission->loadMissing(['task.shift', 'task.room.building']);
        $shiftCode = strtoupper((string) ($submission->task?->shift?->kode_shift ?? ''));
        $buildingCode = strtoupper((string) ($submission->task?->room?->building?->kode_gedung ?? ''));
        $allowNextMorningCheck = str_starts_with($shiftCode, 'S') && $buildingCode === 'GD-A';

        return [
            'stage' => $stage->value,
            'stage_label' => self::stageLabel($stage),
            'sla_hours' => self::slaHours(),
            'verifier_id' => $submission->verifier_id,
            'verifier_name' => $submission->verifier?->full_name,
            'deadline_at' => $deadline?->toIso8601String(),
            'is_overdue' => $isPendingVerification && $deadline !== null && now()->greaterThan($deadline),
            'hours_remaining' => $isPendingVerification && $deadline !== null
                ? round(now()->diffInMinutes($deadline, false) / 60, 1)
                : null,
            'is_redirected' => $submission->redirected_at !== null,
            'redirected_at' => $submission->redirected_at?->toIso8601String(),
            'redirect_reason' => $submission->redirect_reason,
            'redirect_reason_label' => self::reasonLabel($submission->redirect_reason),
            'redirect_note' => $lastRedirect?->note,
            'redirected_by_name' => $lastRedirect?->actor?->full_name,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'verified_at' => $submission->verified_at?->toIso8601String(),
            'verified_by_name' => $submission->verifiedByUser?->full_name,
            'supervisi_2_approved_at' => $submission->supervisi_2_approved_at?->toIso8601String(),
            'supervisi_2_approved_by_name' => $submission->supervisi2Approver?->full_name,
            'supervisi_3_approved_at' => $submission->supervisi_3_approved_at?->toIso8601String(),
            'supervisi_3_approved_by_name' => $submission->supervisi3Approver?->full_name,
            'final_approved_at' => $submission->final_approved_at?->toIso8601String(),
            'final_approved_by_name' => $submission->finalApprover?->full_name,
            'can_act' => $action !== null,
            'action' => $action,
            'requires_onsite' => $requiresOnsite,
            'allow_next_morning_check' => $allowNextMorningCheck,
        ];
    }

    public function summary(User $user): array
    {
        $s1 = $this->supervisi1();
        $s2 = $this->supervisi2();
        $s3 = $this->supervisi3();
        $s4 = $this->supervisi4();
        $now = now();

        $pendingAll = ChecklistSubmission::query()->where('status', SubmissionStatusEnum::SUBMITTED);
        $pendingVerification = $this->scopePendingVerificationStage(clone $pendingAll);

        $overdue = (clone $pendingVerification)->where(function (Builder $q) use ($now) {
            $q->where('verification_deadline_at', '<', $now)
              ->orWhere(function (Builder $q2) use ($now) {
                  $q2->whereNull('verification_deadline_at')
                     ->where('submitted_at', '<', $now->copy()->subHours(self::slaHours()));
              });
        })->count();

        $lastLog = $s1
            ? VerifierDutyLog::query()->where('user_id', $s1->id)->with('changer:id,full_name')->latest('changed_at')->first()
            : null;

        return [
            'sla_hours' => self::slaHours(),
            'my_level' => $user->supervisorLevel()?->value,
            'can_manage_verifier_duty' => $this->canManageVerifierDuty($user),
            'verifier' => $s1 ? [
                'id' => $s1->id,
                'name' => $s1->full_name,
                'is_on_duty' => (bool) $s1->is_on_duty,
                'last_change' => $lastLog ? [
                    'is_on_duty' => $lastLog->is_on_duty,
                    'reason' => $lastLog->reason,
                    'changed_by' => $lastLog->changer?->full_name,
                    'changed_at' => $lastLog->changed_at?->toIso8601String(),
                ] : null,
            ] : null,
            'head' => $s4 ? ['id' => $s4->id, 'name' => $s4->full_name] : null,
            'supervisors' => [
                'supervisi_1' => $s1 ? ['id' => $s1->id, 'name' => $s1->full_name, 'nip' => $s1->nip, 'is_on_duty' => (bool) $s1->is_on_duty] : null,
                'supervisi_2' => $s2 ? ['id' => $s2->id, 'name' => $s2->full_name, 'nip' => $s2->nip] : null,
                'supervisi_3' => $s3 ? ['id' => $s3->id, 'name' => $s3->full_name, 'nip' => $s3->nip] : null,
                'supervisi_4' => $s4 ? ['id' => $s4->id, 'name' => $s4->full_name, 'nip' => $s4->nip] : null,
            ],
            'counts' => [
                'my_queue' => $this->pendingQuery($user, 'mine')->count(),
                'pending_verification' => (clone $pendingVerification)->count(),
                'pending_supervisi_2' => (clone $pendingAll)
                    ->where('verification_stage', VerificationStageEnum::PENDING_SUPERVISI_2->value)->count(),
                'pending_supervisi_3' => (clone $pendingAll)
                    ->where('verification_stage', VerificationStageEnum::PENDING_SUPERVISI_3->value)->count(),
                'pending_final_approval' => (clone $pendingAll)
                    ->where('verification_stage', VerificationStageEnum::PENDING_FINAL_APPROVAL->value)->count(),
                'overdue' => $overdue,
                'redirected_to_head' => (clone $pendingVerification)->whereNotNull('redirected_at')->count(),
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Notifikasi
    // ------------------------------------------------------------------

    private function notifySubmitted(User $recipient, ChecklistSubmission $submission, bool $redirected): void
    {
        $submission->loadMissing(['task.room', 'cs']);
        $roomName = $submission->task?->room?->nama_ruangan ?? 'Ruangan';
        $csName = $submission->cs?->full_name ?? 'CS';

        NotificationService::send(
            $recipient->id,
            'checklist_submitted',
            "Laporan Kebersihan Baru: {$roomName}",
            "CS {$csName} menyerahkan laporan kebersihan ruang {$roomName}."
                . ($redirected ? ' Laporan langsung dialihkan kepada Anda karena Supervisi 1 tidak bertugas.' : '')
                . ' Batas verifikasi ' . self::slaHours() . ' jam kalender.',
            [
                'submission_id' => $submission->id,
                'room_name' => $roomName,
                'room_code' => $submission->task?->room?->kode_ruangan,
                'cs_name' => $csName,
                'submission_time' => $submission->submitted_at?->toDateTimeString(),
            ],
            'both'
        );
    }

    public function notifyNextApprover(?User $recipient, ChecklistSubmission $submission, string $stageLabel): void
    {
        if (!$recipient) {
            Log::warning("Approval tahap berikutnya tidak dapat diberitahukan ({$stageLabel}): akun belum dikonfigurasi.", [
                'submission_id' => $submission->id,
            ]);
            return;
        }

        $submission->loadMissing(['task.room']);
        $roomName = $submission->task?->room?->nama_ruangan ?? 'Ruangan';

        NotificationService::send(
            $recipient->id,
            'checklist_final_approval',
            "Menunggu {$stageLabel}: {$roomName}",
            "Laporan kebersihan ruang {$roomName} menunggu persetujuan Anda ({$stageLabel}).",
            ['submission_id' => $submission->id, 'room_name' => $roomName],
            'in_app'
        );
    }

    public function notifyFinalApprovalNeeded(ChecklistSubmission $submission): void
    {
        $this->notifyNextApprover($this->supervisi4(), $submission, 'Approval Akhir Supervisi 4');
    }
}
