<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_term_reports', function (Blueprint $table) {
            $table->json('session_calculation_snapshot')->nullable();
        });

        Schema::create('publication_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('report_id')->nullable()->constrained('student_term_reports')->cascadeOnDelete();
            $table->foreignId('result_id')->nullable()->constrained('results')->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->string('status', 16)->default('pending');
            $table->string('reason', 500);
            $table->json('proposal');
            $table->json('impact');
            $table->char('fingerprint', 64);
            $table->timestamps();
        });

        Schema::table('student_term_report_revisions', function (Blueprint $table) {
            $table->json('previous_report')->nullable();
            $table->longText('previous_html')->nullable();
            $table->foreignId('correction_id')->nullable()->constrained('publication_corrections')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('student_term_report_revisions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('correction_id');
            $table->dropColumn(['previous_report', 'previous_html']);
        });
        Schema::dropIfExists('publication_corrections');
        Schema::table('student_term_reports', function (Blueprint $table) {
            $table->dropColumn('session_calculation_snapshot');
        });
    }
};
