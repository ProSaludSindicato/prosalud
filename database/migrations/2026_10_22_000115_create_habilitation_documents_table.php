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
        Schema::create('habilitation_documents', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('document_type', 50);
            $table->string('document_number', 50);
            $table->string('full_name')->nullable();
            $table->string('email')->nullable();
            $table->string('process')->nullable();
            $table->string('file_disk')->default('prosalud-private');
            $table->string('file_path');
            $table->string('file_original_name');
            $table->string('file_mime', 100);
            $table->unsignedInteger('file_size');
            $table->string('status', 30);
            $table->string('extraction_status', 30);
            $table->json('extracted_data')->nullable();
            $table->json('reviewed_data')->nullable();
            $table->json('validation_issues')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('export_batch_id')->nullable()->constrained('habilitation_export_batches')->nullOnDelete();
            $table->timestamp('exported_at')->nullable();
            $table->timestamps();

            $table->index('document_number');
            $table->index(['status', 'created_at']);
            $table->index('kind');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('habilitation_documents');
    }
};
