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
        Schema::create('habilitation_requirement_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('habilitation_hospital_id');
            $table->string('name');
            $table->json('process_aliases')->nullable();
            $table->timestamps();

            $table->unique(['habilitation_hospital_id', 'name'], 'habilitation_profiles_hospital_name_unique');
            $table->foreign('habilitation_hospital_id', 'habilitation_profiles_hospital_fk')->references('id')->on('habilitation_hospitals')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('habilitation_requirement_profiles');
    }
};
