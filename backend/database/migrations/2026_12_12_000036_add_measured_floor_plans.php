<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::table('floor_plans', function (Blueprint $t) {
            $t->unsignedInteger('hall_width_cm')->nullable();
            $t->unsignedInteger('hall_depth_cm')->nullable();
            $t->json('metric_keepouts')->nullable();
            $t->json('legacy_snapshot')->nullable();
        });
        Schema::table('booth_layouts', function (Blueprint $t) {
            $t->foreignId('archived_floor_plan_id')->nullable()->constrained('floor_plans')->restrictOnDelete();
        });
        Schema::create('floor_plan_metric_placements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('floor_plan_id')->constrained('floor_plans')->restrictOnDelete();
            $t->foreignId('booth_id')->unique()->constrained('booths')->restrictOnDelete();
            foreach (['x', 'y', 'width', 'height'] as $field) $t->unsignedInteger($field);
            $t->unsignedSmallInteger('orientation')->default(0);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('floor_plans')->whereNotNull('hall_width_cm')->exists()
            || DB::table('floor_plan_metric_placements')->exists()
            || DB::table('booth_layouts')->whereNotNull('archived_floor_plan_id')->exists()) {
            throw new RuntimeException('Retain measured hall geometry and archived references; use a forward correction.');
        }
        Schema::drop('floor_plan_metric_placements');
        Schema::table('booth_layouts', fn (Blueprint $t) => $t->dropConstrainedForeignId('archived_floor_plan_id'));
        Schema::table('floor_plans', fn (Blueprint $t) => $t->dropColumn(['hall_width_cm', 'hall_depth_cm', 'metric_keepouts', 'legacy_snapshot']));
    }
};
