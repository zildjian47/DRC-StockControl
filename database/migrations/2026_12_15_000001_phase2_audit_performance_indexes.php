<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->index('adjustment_type');
        });

        Schema::table('production_ngs', function (Blueprint $table) {
            $table->index('problem_reason');
        });

        Schema::table('problem_delays', function (Blueprint $table) {
            $table->index('problem_reason');
        });

        Schema::table('items', function (Blueprint $table) {
            $table->index('type');
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropIndex(['type']);
        });

        Schema::table('problem_delays', function (Blueprint $table) {
            $table->dropIndex(['problem_reason']);
        });

        Schema::table('production_ngs', function (Blueprint $table) {
            $table->dropIndex(['problem_reason']);
        });

        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->dropIndex(['adjustment_type']);
        });
    }
};