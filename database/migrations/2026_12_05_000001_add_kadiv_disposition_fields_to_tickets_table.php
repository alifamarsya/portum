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
        Schema::table('tickets', function (Blueprint $table) {
            $table->string('disposition_decision')->nullable()->after('disposition_notes');
            $table->text('disposition_reason')->nullable()->after('disposition_decision');
            $table->string('disposition_file_path')->nullable()->after('disposition_reason');
            $table->string('disposition_file_name')->nullable()->after('disposition_file_path');
            $table->foreignId('disposition_by')->nullable()->after('disposition_file_name')->constrained('users')->nullOnDelete();
            $table->timestamp('disposition_at')->nullable()->after('disposition_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropForeign(['disposition_by']);
            $table->dropColumn(['disposition_decision', 'disposition_reason', 'disposition_file_path', 'disposition_file_name', 'disposition_by', 'disposition_at']);
        });
    }
};
