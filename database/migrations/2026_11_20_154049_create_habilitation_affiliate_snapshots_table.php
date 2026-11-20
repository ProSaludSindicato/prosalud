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
        Schema::create('habilitation_affiliate_snapshots', function (Blueprint $table) {
            $table->id();
            $table->string('document_type', 50)->nullable();
            $table->string('document_number', 50)->unique();
            $table->string('full_name')->nullable();
            $table->string('email')->nullable();
            $table->string('hospital')->nullable();
            $table->string('process')->nullable();
            $table->timestamp('synced_at');
            $table->timestamps();

            $table->index('hospital');
            $table->index('process');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('habilitation_affiliate_snapshots');
    }
};
