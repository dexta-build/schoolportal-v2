<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_card_config', function (Blueprint $table) {
            $table->string('principal_title', 255)->default('Principal')->change();
        });
    }

    public function down(): void
    {
        Schema::table('report_card_config', function (Blueprint $table) {
            $table->string('principal_title', 50)->default('Principal')->change();
        });
    }
};
