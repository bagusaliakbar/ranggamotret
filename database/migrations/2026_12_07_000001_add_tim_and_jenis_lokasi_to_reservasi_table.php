<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservasi', function (Blueprint $table) {
            if (!Schema::hasColumn('reservasi', 'jenis_lokasi')) {
                $table->string('jenis_lokasi', 20)->default('Outdoor')->after('lokasi');
            }
            if (!Schema::hasColumn('reservasi', 'tim')) {
                $table->string('tim', 20)->nullable()->after('jenis_lokasi');
            }
        });
    }

    public function down(): void
    {
        Schema::table('reservasi', function (Blueprint $table) {
            $columns = [];
            if (Schema::hasColumn('reservasi', 'tim')) {
                $columns[] = 'tim';
            }
            if (Schema::hasColumn('reservasi', 'jenis_lokasi')) {
                $columns[] = 'jenis_lokasi';
            }
            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
