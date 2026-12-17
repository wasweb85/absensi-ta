<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('siswa') && ! Schema::hasColumn('siswa', 'tanggal_masuk')) {
            Schema::table('siswa', function (Blueprint $table) {
                $table->date('tanggal_masuk')->nullable()->after('status');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('siswa') && Schema::hasColumn('siswa', 'tanggal_masuk')) {
            Schema::table('siswa', function (Blueprint $table) {
                $table->dropColumn('tanggal_masuk');
            });
        }
    }
};
