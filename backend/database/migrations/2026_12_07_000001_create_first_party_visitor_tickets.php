<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
    public function up(): void
    {
        Schema::create('visitor_ticket_policies',function(Blueprint $t){
            $t->foreignId('exhibition_id')->primary()->constrained()->restrictOnDelete();
            $t->boolean('enabled')->default(false);$t->boolean('delivery_enabled')->default(false);$t->boolean('allow_reentry')->default(false);
            $t->timestamp('automatic_delivery_from')->nullable();
            $t->foreignId('approved_by')->constrained('users')->restrictOnDelete();$t->text('reason');$t->timestamps();
        });
        Schema::create('visitor_qr_tickets',function(Blueprint $t){
            $t->uuid('id')->primary();$t->foreignId('submission_id')->constrained('intake_submissions')->restrictOnDelete();
            $t->foreignId('exhibition_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('active_submission_id')->nullable()->unique();
            $t->foreign('active_submission_id')->references('id')->on('intake_submissions')->restrictOnDelete();
            $t->unsignedInteger('version');$t->char('token_hash',64)->unique();$t->text('encrypted_token')->nullable();
            $t->date('visit_date');$t->timestamp('expires_at');$t->timestamp('revoked_at')->nullable();$t->timestamp('created_at');
            $t->unique(['submission_id','version']);
        });
        Schema::create('visitor_gate_scans',function(Blueprint $t){
            $t->uuid('id')->primary();$t->foreignId('exhibition_id')->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('submission_id')->nullable()->constrained('intake_submissions')->restrictOnDelete();
            $t->uuid('ticket_id')->nullable();$t->foreign('ticket_id')->references('id')->on('visitor_qr_tickets')->restrictOnDelete();
            $t->char('request_hash',64);$t->char('token_hash',64)->nullable();$t->char('device_hash',64);$t->date('local_day');
            $t->string('result',40);$t->string('method',50);$t->unsignedInteger('entry_sequence')->nullable();$t->text('reason')->nullable();
            $t->foreignId('admission_id')->nullable()->constrained('visitor_admissions')->restrictOnDelete();$t->timestamp('created_at',6);
            $t->unique(['submission_id','local_day','entry_sequence'],'visitor_gate_entry_sequence');
            $t->index(['exhibition_id','local_day','result']);
        });
        Schema::create('visitor_ticket_audits',function(Blueprint $t){
            $t->id();$t->foreignId('exhibition_id')->constrained()->restrictOnDelete();
            $t->foreignId('submission_id')->nullable()->constrained('intake_submissions')->restrictOnDelete();
            $t->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('action',40);$t->text('reason')->nullable();$t->timestamp('created_at');
        });
    }
    public function down(): void
    {
        foreach(['visitor_ticket_audits','visitor_gate_scans','visitor_qr_tickets','visitor_ticket_policies'] as $t)
            if(DB::table($t)->exists())throw new RuntimeException('Preserve ticket and admission evidence; use code-first rollback.');
        foreach(['visitor_ticket_audits','visitor_gate_scans','visitor_qr_tickets','visitor_ticket_policies'] as $t)Schema::dropIfExists($t);
    }
};
