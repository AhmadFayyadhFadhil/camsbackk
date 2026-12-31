<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Tambah kolom nip dan employment_type pada tabel users
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'nip')) {
                $table->string('nip', 30)->nullable()->unique()->after('username');
            }
            if (!Schema::hasColumn('users', 'employment_type')) {
                $table->string('employment_type', 20)->nullable()->default('tetap')->index()->after('is_on_duty');
            }
        });

        // 2. Tambah kolom timestamp & approver untuk Supervisi 2 dan Supervisi 3
        //    (verified_at/by dipakai Supervisi 1, final_approved_at/by dipakai Supervisi 4)
        Schema::table('checklist_submissions', function (Blueprint $table) {
            if (!Schema::hasColumn('checklist_submissions', 'supervisi_2_approved_at')) {
                $table->timestamp('supervisi_2_approved_at')->nullable()->after('verified_by');
            }
            if (!Schema::hasColumn('checklist_submissions', 'supervisi_2_approved_by')) {
                $table->uuid('supervisi_2_approved_by')->nullable()->after('supervisi_2_approved_at');
                $table->foreign('supervisi_2_approved_by')->references('id')->on('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('checklist_submissions', 'supervisi_3_approved_at')) {
                $table->timestamp('supervisi_3_approved_at')->nullable()->after('supervisi_2_approved_by');
            }
            if (!Schema::hasColumn('checklist_submissions', 'supervisi_3_approved_by')) {
                $table->uuid('supervisi_3_approved_by')->nullable()->after('supervisi_3_approved_at');
                $table->foreign('supervisi_3_approved_by')->references('id')->on('users')->nullOnDelete();
            }
        });

        // 3. Normalisasi nilai supervisor_level lama (jika ada) ke skema 4 level
        DB::table('users')->where('supervisor_level', 'verifier')->update(['supervisor_level' => 'supervisi_1']);
        DB::table('users')->where('supervisor_level', 'head')->update(['supervisor_level' => 'supervisi_2']);
        DB::table('users')->where('supervisor_level', 'operational')->update(['supervisor_level' => 'supervisi_3']);
    }

    public function down(): void
    {
        Schema::table('checklist_submissions', function (Blueprint $table) {
            if (Schema::hasColumn('checklist_submissions', 'supervisi_3_approved_by')) {
                $table->dropForeign(['supervisi_3_approved_by']);
                $table->dropColumn(['supervisi_3_approved_at', 'supervisi_3_approved_by']);
            }
            if (Schema::hasColumn('checklist_submissions', 'supervisi_2_approved_by')) {
                $table->dropForeign(['supervisi_2_approved_by']);
                $table->dropColumn(['supervisi_2_approved_at', 'supervisi_2_approved_by']);
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'employment_type')) {
                $table->dropIndex(['employment_type']);
                $table->dropColumn('employment_type');
            }
            if (Schema::hasColumn('users', 'nip')) {
                $table->dropUnique(['nip']);
                $table->dropColumn('nip');
            }
        });
    }
};
