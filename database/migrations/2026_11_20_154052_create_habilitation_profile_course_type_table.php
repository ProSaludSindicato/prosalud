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
        Schema::create('habilitation_profile_course_type', function (Blueprint $table) {
            $table->foreignId('habilitation_requirement_profile_id');
            $table->foreignId('habilitation_course_type_id');
            $table->foreign('habilitation_requirement_profile_id', 'habilitation_profile_course_profile_fk')->references('id')->on('habilitation_requirement_profiles')->cascadeOnDelete();
            $table->foreign('habilitation_course_type_id', 'habilitation_profile_course_course_fk')->references('id')->on('habilitation_course_types')->cascadeOnDelete();

            $table->primary(['habilitation_requirement_profile_id', 'habilitation_course_type_id'], 'habilitation_profile_course_primary');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('habilitation_profile_course_type');
    }
};
