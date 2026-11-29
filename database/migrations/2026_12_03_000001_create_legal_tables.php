<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9: legal escalation. Every record is internal (privileged legal
 * work): none of these tables is exposed to the school portal.
 * State changes go through LegalEscalationService only.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Serasa negativation: analysis -> approval -> inclusion -> exclusion,
        // or an explicit, justified decision not to negativate.
        Schema::create('serasa_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debt_id')->constrained()->restrictOnDelete();
            $table->string('status'); // pending_review | approved | rejected | included | excluded | skipped
            $table->text('analysis_notes')->nullable();
            $table->string('evidence_path')->nullable(); // private disk
            $table->string('evidence_original_name')->nullable();
            $table->text('skip_justification')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_notes')->nullable();
            $table->date('included_on')->nullable();
            $table->foreignId('included_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('excluded_on')->nullable();
            $table->text('exclusion_reason')->nullable();
            $table->timestamps();
            $table->index(['debt_id', 'status']);
        });

        Schema::create('extrajudicial_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debt_id')->constrained()->restrictOnDelete();
            $table->string('status'); // draft | sent | delivered | returned | responded | cancelled
            $table->json('document_checklist'); // {item_key: bool}, items from config('legal.notice_checklist')
            $table->string('notice_path')->nullable(); // private disk: the notice actually sent
            $table->string('notice_original_name')->nullable();
            $table->string('delivery_method')->nullable();
            $table->string('tracking_code')->nullable();
            $table->date('sent_on')->nullable();
            $table->date('delivered_on')->nullable();
            $table->date('response_deadline')->nullable();
            $table->date('responded_on')->nullable();
            $table->text('response_notes')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'response_deadline']);
        });

        // Review (should we sue?) is kept apart from the filing itself.
        Schema::create('judicial_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debt_id')->constrained()->restrictOnDelete();
            $table->string('stage'); // judicial_review | filing_approved | not_filed | filed | closed
            $table->text('review_notes')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_decision_notes')->nullable();
            $table->string('lawyer_name')->nullable();
            $table->string('lawyer_oab')->nullable();
            $table->string('court')->nullable();
            $table->string('case_number')->nullable();
            $table->date('filed_on')->nullable();
            $table->date('closed_on')->nullable();
            $table->string('outcome')->nullable();
            $table->text('closure_notes')->nullable();
            $table->timestamps();
            $table->index(['debt_id', 'stage']);
        });

        // Deadlines, hearings, expenses and docket movements of a case.
        Schema::create('judicial_case_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('judicial_case_id')->constrained()->cascadeOnDelete();
            $table->string('type'); // deadline | hearing | expense | movement
            $table->string('title');
            $table->dateTime('occurs_at'); // due date, hearing time, expense or movement date
            $table->unsignedBigInteger('amount_cents')->nullable(); // expenses only
            $table->text('notes')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['type', 'completed_at', 'occurs_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('judicial_case_events');
        Schema::dropIfExists('judicial_cases');
        Schema::dropIfExists('extrajudicial_notices');
        Schema::dropIfExists('serasa_records');
    }
};
