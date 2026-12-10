<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mk_units', function (Blueprint $table) {
            $table->timestamp('koordinator_ditetapkan_pada')->nullable()->after('is_active');
        });

        // Penawaran yang sudah berjalan dianggap sudah diputuskan: yang sudah
        // punya kelas, dan yang sudah memakai salinan MK prodi.
        DB::table('mk_units')
            ->whereIn('id', DB::table('kelas_mk')->select('mk_unit_id'))
            ->orWhereIn('mk_id', DB::table('mk')->whereNotNull('mk_induk_id')->select('id'))
            ->update(['koordinator_ditetapkan_pada' => now()]);
    }

    public function down(): void
    {
        Schema::table('mk_units', function (Blueprint $table) {
            $table->dropColumn('koordinator_ditetapkan_pada');
        });
    }
};
