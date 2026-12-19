<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kelas_mk_mahasiswa', function (Blueprint $table) {
            // Urutan peserta mengikuti daftar dari Sintesys; null = ditambah manual.
            $table->unsignedInteger('urutan')->nullable()->after('mahasiswa_id');
        });
    }

    public function down(): void
    {
        Schema::table('kelas_mk_mahasiswa', function (Blueprint $table) {
            $table->dropColumn('urutan');
        });
    }
};
