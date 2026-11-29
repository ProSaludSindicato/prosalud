<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('habilitation_affiliate_snapshots', function (Blueprint $table) {
            $table->boolean('has_active_agreement')->default(true)->after('process')->index();
        });

        // Hasta ahora el hospital solo se guardaba cuando el afiliado tenía un convenio activo en ProSanet.
        DB::table('habilitation_affiliate_snapshots')->whereNull('hospital')->update(['has_active_agreement' => false]);
    }

    public function down(): void
    {
        Schema::table('habilitation_affiliate_snapshots', function (Blueprint $table) {
            $table->dropColumn('has_active_agreement');
        });
    }
};
