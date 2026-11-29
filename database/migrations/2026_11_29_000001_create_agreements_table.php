<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Negotiated settlements for a debt. A row is either a simple payment
 * promise (kind=promise) or a formal agreement (kind=agreement).
 *
 * Neither a promise nor a signed agreement ever settles the debt or earns
 * commission: only confirmed payments (Phase 7) can do that. The original
 * debt_installments stay untouched; the agreement keeps its own snapshot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debt_id')->constrained()->cascadeOnDelete();
            // Rule snapshot used to evaluate discount/installment limits at proposal time.
            $table->foreignId('contract_version_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind'); // promise | agreement
            $table->string('status'); // pending_approval | approved | signed | completed | broken | cancelled | rejected

            // Snapshot of the debt at proposal time, in integer centavos.
            $table->unsignedBigInteger('original_principal_cents');
            $table->unsignedBigInteger('original_interest_cents');
            $table->unsignedBigInteger('original_fine_cents');
            $table->unsignedBigInteger('original_correction_cents');

            // Negotiated terms.
            $table->unsignedBigInteger('discount_cents')->default(0);
            $table->unsignedBigInteger('negotiated_total_cents');
            $table->unsignedBigInteger('entry_amount_cents')->default(0);
            $table->unsignedSmallInteger('installments_count')->default(0); // excludes the entry payment
            $table->date('first_due_date');

            // Approval: proposals beyond the contract limits (or with no limits configured) need a manager.
            $table->boolean('requires_approval')->default(false);
            $table->json('approval_reasons')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('decision_notes')->nullable();

            // Acceptance by the guardian (formal agreements only).
            $table->timestamp('accepted_at')->nullable();
            $table->string('acceptance_channel')->nullable();
            $table->string('acceptance_evidence_path')->nullable(); // relative path on the private disk
            $table->string('acceptance_evidence_original_name')->nullable();
            $table->foreignId('signed_recorded_by')->nullable()->constrained('users')->nullOnDelete();

            // Closure.
            $table->timestamp('closed_at')->nullable();
            $table->text('close_reason')->nullable();

            // Internal notes: never shown to school users.
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['debt_id', 'status']);
        });

        Schema::create('agreement_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agreement_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('installment_number'); // 0 = entry payment
            $table->date('due_date');
            $table->unsignedBigInteger('amount_cents');
            // Only Phase 7 reconciliation of confirmed payments may write this.
            $table->unsignedBigInteger('paid_cents')->default(0);
            $table->string('status')->default('open'); // open | partial | paid | cancelled
            $table->timestamps();

            $table->unique(['agreement_id', 'installment_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agreement_installments');
        Schema::dropIfExists('agreements');
    }
};
