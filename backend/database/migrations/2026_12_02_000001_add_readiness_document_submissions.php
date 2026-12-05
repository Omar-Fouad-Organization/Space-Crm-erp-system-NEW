<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('readiness_document_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('result_id')->constrained('readiness_results')->restrictOnDelete();
            $table->foreignId('participant_id')->constrained('b2b_participants')->restrictOnDelete();
            $table->foreignId('exhibition_id')->constrained()->restrictOnDelete();
            $table->uuid('membership_id');
            $table->foreign('membership_id')->references('id')->on('portal_memberships')->restrictOnDelete();
            $table->uuid('identity_id');
            $table->uuid('media_id')->unique(); // Website authority: deliberately no cross-database FK.
            $table->unsignedInteger('requirement_version');
            $table->unsignedInteger('result_version');
            $table->char('sha256', 64);
            $table->uuid('scan_reference');
            $table->timestamp('scanned_at');
            $table->unsignedInteger('bytes');
            $table->timestamp('created_at');
            $table->unique(['result_id', 'result_version']);
        });
    }

    public function down(): void
    {
        if (DB::table('readiness_document_submissions')->exists()) {
            throw new RuntimeException('Preserve submitted evidence/history; disable the flag and roll code forward.');
        }
        Schema::dropIfExists('readiness_document_submissions');
    }
};
