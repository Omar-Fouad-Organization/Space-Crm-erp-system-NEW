<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $t) {
            // Derivative of the original accepted payload. No inferred legacy backfill.
            $t->date('visitor_visit_date')->nullable();
            $t->index(['exhibition_id', 'type', 'visitor_visit_date'], 'visitor_registration_day');
        });
        Schema::create('visitor_admission_inbox', function (Blueprint $t) {
            $t->id();
            $t->foreignId('exhibition_id')->constrained()->restrictOnDelete();
            $t->string('source', 60); $t->string('external_event_id', 128);
            $t->char('payload_hash', 64); $t->text('evidence');
            $t->string('state', 30)->default('pending');
            $t->string('reason', 60)->nullable(); $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable(); $t->timestamp('received_at'); $t->timestamp('processed_at')->nullable();
            $t->unique(['source', 'exhibition_id', 'external_event_id'], 'visitor_source_event');
            $t->index(['state', 'next_attempt_at']);
        });
        Schema::create('visitor_identity_mappings', function (Blueprint $t) {
            $t->id(); $t->foreignId('exhibition_id')->constrained()->restrictOnDelete();
            $t->foreignId('submission_id')->constrained('intake_submissions')->restrictOnDelete();
            $t->uuid('source_id'); $t->string('site', 80); $t->string('source', 60);
            $t->char('external_identity_hash', 64); $t->text('external_identity'); $t->timestamp('created_at');
            $t->unique(['source', 'exhibition_id', 'external_identity_hash'], 'visitor_external_identity');
            $t->index(['submission_id', 'exhibition_id']);
        });
        Schema::create('visitor_admissions', function (Blueprint $t) {
            $t->id(); $t->foreignId('inbox_id')->unique()->constrained('visitor_admission_inbox')->restrictOnDelete();
            $t->foreignId('exhibition_id')->constrained()->restrictOnDelete();
            $t->foreignId('submission_id')->constrained('intake_submissions')->restrictOnDelete();
            $t->foreignId('mapping_id')->constrained('visitor_identity_mappings')->restrictOnDelete();
            $t->string('action', 10); $t->string('source', 60); $t->string('external_event_id', 128);
            $t->string('provider_time', 40); $t->timestamp('occurred_at', 6); $t->timestamp('received_at');
            $t->date('local_day'); $t->string('timezone', 80); $t->string('verification_method', 80);
            $t->text('device_reference')->nullable(); $t->char('evidence_hash', 64); $t->timestamp('created_at');
            $t->index(['exhibition_id', 'local_day', 'action'], 'visitor_attendance_day');
            $t->index(['submission_id', 'action', 'occurred_at'], 'visitor_attendance_history');
        });
        Schema::create('visitor_admission_reviews', function (Blueprint $t) {
            $t->id(); $t->foreignId('inbox_id')->constrained('visitor_admission_inbox')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('from_state', 30); $t->string('to_state', 30); $t->text('reason'); $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        // Operational rollback is code-first: retain evidence. Never run down on populated tables.
        foreach (['visitor_admission_reviews', 'visitor_admissions', 'visitor_identity_mappings', 'visitor_admission_inbox'] as $table) {
            if (\Illuminate\Support\Facades\DB::table($table)->exists()) {
                throw new RuntimeException('Attendance evidence exists: preserve schema during application rollback.');
            }
        }
        foreach (['visitor_admission_reviews', 'visitor_admissions', 'visitor_identity_mappings', 'visitor_admission_inbox'] as $table) { Schema::dropIfExists($table); }
        Schema::table('intake_submissions', function (Blueprint $t) { $t->dropIndex('visitor_registration_day'); $t->dropColumn('visitor_visit_date'); });
    }
};
