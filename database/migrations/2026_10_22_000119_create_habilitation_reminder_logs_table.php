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
        Schema::create('habilitation_reminder_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('habilitation_expiration_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stage', 30);
            $table->string('recipient');
            $table->date('expires_at')->nullable();
            $table->string('status', 20);
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['habilitation_expiration_id', 'stage', 'expires_at'], 'habilitation_reminder_unique_stage');
            $table->index(['stage', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('habilitation_reminder_logs');
    }
};
