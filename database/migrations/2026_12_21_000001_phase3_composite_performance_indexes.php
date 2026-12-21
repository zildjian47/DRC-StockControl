<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lot_tracers', function (Blueprint $table) {
            $table->index(['status_lot', 'target_item_id'], 'idx_lt_status_target');
            $table->index(['status_lot', 'material_item_id'], 'idx_lt_status_material');
            $table->index('finished_at', 'idx_lt_finished_at');
        });

        Schema::table('boms', function (Blueprint $table) {
            $table->index(['deleted_at', 'is_trigger', 'input_item_id'], 'idx_boms_del_trig_in');
            $table->index(['bom_group', 'deleted_at'], 'idx_boms_group_del');
        });

        Schema::table('problem_delays', function (Blueprint $table) {
            $table->index('incident_date', 'idx_pd_incident_date');
        });
    }

    public function down(): void
    {
        Schema::table('problem_delays', function (Blueprint $table) {
            $table->dropIndex('idx_pd_incident_date');
        });

        Schema::table('boms', function (Blueprint $table) {
            $table->dropIndex('idx_boms_group_del');
            $table->dropIndex('idx_boms_del_trig_in');
        });

        Schema::table('lot_tracers', function (Blueprint $table) {
            $table->dropIndex('idx_lt_finished_at');
            $table->dropIndex('idx_lt_status_material');
            $table->dropIndex('idx_lt_status_target');
        });
    }
};