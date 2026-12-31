<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('findings', function (Blueprint $table) {
            // Izinkan pelaporan lokasi di luar data master ruangan
            $table->uuid('room_id')->nullable()->change();

            if (!Schema::hasColumn('findings', 'manual_location')) {
                $table->string('manual_location', 255)->nullable()->after('room_id');
            }
            if (!Schema::hasColumn('findings', 'reporter_name')) {
                $table->string('reporter_name', 100)->nullable()->after('reported_by');
            }
            if (!Schema::hasColumn('findings', 'reporter_department')) {
                $table->string('reporter_department', 100)->nullable()->after('reporter_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('findings', function (Blueprint $table) {
            $cols = array_filter(
                ['manual_location', 'reporter_name', 'reporter_department'],
                fn ($c) => Schema::hasColumn('findings', $c)
            );
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
