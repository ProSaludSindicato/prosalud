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
        Schema::table('habilitation_documents', function (Blueprint $table) {
            $table->string('hospital')->nullable()->after('process');
        });

        Schema::table('habilitation_expirations', function (Blueprint $table) {
            $table->foreignId('habilitation_course_type_id')->nullable()->after('kind')->constrained()->nullOnDelete();
            $table->date('issued_at')->nullable()->after('item_name');
            $table->boolean('has_registered_expiration')->default(true)->after('expires_at');
            $table->string('source_status', 50)->nullable()->after('has_registered_expiration');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('habilitation_expirations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('habilitation_course_type_id');
            $table->dropColumn(['issued_at', 'has_registered_expiration', 'source_status']);
        });

        Schema::table('habilitation_documents', function (Blueprint $table) {
            $table->dropColumn('hospital');
        });
    }
};
