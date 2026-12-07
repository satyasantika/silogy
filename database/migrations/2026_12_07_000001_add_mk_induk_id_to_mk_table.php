<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mk', function (Blueprint $table) {
            $table->foreignUuid('mk_induk_id')->nullable()
                ->after('koordinator_mk_id')
                ->constrained('mk')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mk', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mk_induk_id');
        });
    }
};
