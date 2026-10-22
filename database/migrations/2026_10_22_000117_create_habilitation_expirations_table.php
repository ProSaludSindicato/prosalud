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
        Schema::create('habilitation_expirations', function (Blueprint $table) {
            $table->id();
            $table->string('document_type', 50)->nullable();
            $table->string('document_number', 50);
            $table->string('full_name')->nullable();
            $table->string('email')->nullable();
            $table->string('kind', 20);
            $table->string('item_name');
            $table->date('expires_at');
            $table->timestamp('synced_at');
            $table->timestamps();

            $table->unique(['document_number', 'kind', 'item_name']);
            $table->index('expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('habilitation_expirations');
    }
};
