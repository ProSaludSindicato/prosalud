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
        Schema::table('habilitation_course_types', function (Blueprint $table) {
            $table->unsignedSmallInteger('prosanet_id')->nullable()->unique()->after('id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('habilitation_course_types', function (Blueprint $table) {
            $table->dropUnique(['prosanet_id']);
            $table->dropColumn('prosanet_id');
        });
    }
};
