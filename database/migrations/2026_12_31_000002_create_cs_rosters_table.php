<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('cs_rosters')) {
            Schema::create('cs_rosters', function (Blueprint $table) {
                $table->uuid('id')->primary()->default(DB::raw('(UUID())'));
                $table->uuid('cs_user_id');
                $table->date('tanggal');
                $table->string('shift_code', 5); // P | S | X | HR
                $table->uuid('building_id')->nullable();
                $table->string('catatan', 255)->nullable();
                $table->uuid('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['cs_user_id', 'tanggal']);
                $table->index(['tanggal', 'shift_code']);
                $table->foreign('cs_user_id')->references('id')->on('users')->cascadeOnDelete();
                $table->foreign('building_id')->references('id')->on('buildings')->nullOnDelete();
                $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cs_rosters');
    }
};
