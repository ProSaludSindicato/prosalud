<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('convenio_tracking_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('convenio_email_tracking_id')
                ->constrained('convenio_email_tracking', 'id', 'cta_tracking_fk')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users', 'id', 'cta_user_fk')
                ->nullOnDelete();
            $table->unsignedBigInteger('president_sign_batch_id')->nullable();
            $table->string('action', 60);
            $table->string('source', 20);
            $table->string('from_estado', 40)->nullable();
            $table->string('to_estado', 40)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['convenio_email_tracking_id', 'created_at'], 'cta_tracking_created_idx');
            $table->index(['user_id', 'action'], 'cta_user_action_idx');
            $table->index('president_sign_batch_id', 'cta_batch_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('convenio_tracking_activities');
    }
};
