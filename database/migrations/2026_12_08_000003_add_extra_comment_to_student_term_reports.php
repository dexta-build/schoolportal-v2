<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_term_reports', function (Blueprint $table) {
            $table->text('extra_comment')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('student_term_reports', function (Blueprint $table) {
            $table->dropColumn('extra_comment');
        });
    }
};
