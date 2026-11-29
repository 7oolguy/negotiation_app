<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7 — payments (Option A: money goes straight to the school's
 * beneficiary account at the PSP; BomTrato only issues and reconciles).
 *
 * Distinct states, never collapsed:
 *   charge created  (payment_charges.status = created)
 *   payment confirmed (payment_transactions.status = confirmed)
 *   funds settled at the PSP (payment_transactions.status = settled)
 * Refunds/reversals are new rows (transactions + negative allocations); nothing is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Beneficiary account at the PSP. Charges may only target verified accounts.
        Schema::create('school_payment_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legal_entity_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('school_id')->nullable()->constrained()->nullOnDelete(); // null = covers every school of the legal entity
            $table->string('provider'); // adapter key, e.g. "fake"
            $table->string('provider_account_ref')->nullable(); // PSP onboarding/sub-account id
            $table->string('beneficiary_name');
            $table->string('beneficiary_document', 14); // CNPJ digits
            $table->string('verification_status')->default('pending'); // pending | verified | rejected | suspended
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_account_ref']);
        });

        Schema::create('payment_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_payment_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('guardian_id')->constrained()->restrictOnDelete(); // payer
            $table->string('provider');
            $table->string('provider_charge_id')->nullable();
            $table->string('method'); // pix | boleto
            $table->unsignedBigInteger('amount_cents');
            $table->date('due_date');
            $table->string('status')->default('created'); // created | partially_paid | paid | cancelled | expired
            // Opaque token for the public payer page: exposes only this charge's instructions.
            $table->string('public_token', 64)->unique();
            $table->text('pix_copy_paste')->nullable();
            $table->string('boleto_digitable_line')->nullable();
            $table->string('boleto_url')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['provider', 'provider_charge_id']);
        });

        // What a charge pays: one charge may cover several debts (e.g. siblings with the same guardian).
        Schema::create('payment_charge_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_charge_id')->constrained()->cascadeOnDelete();
            $table->foreignId('debt_id')->constrained()->restrictOnDelete();
            $table->foreignId('agreement_installment_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('position'); // allocation order for partial payments
            $table->unsignedBigInteger('amount_cents');
            $table->timestamps();

            $table->unique(['payment_charge_id', 'position']);
        });

        // Raw, verified provider notifications. The unique key makes ingestion idempotent.
        Schema::create('provider_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider');
            $table->string('idempotency_key');
            $table->string('event_type');
            $table->string('provider_charge_id')->nullable();
            $table->string('provider_transaction_id')->nullable();
            $table->json('payload');
            $table->timestamp('occurred_at')->nullable();
            $table->string('processing_status')->default('pending'); // pending | processed | deferred | unmatched | failed
            $table->text('processing_error')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'idempotency_key']);
            $table->index(['processing_status', 'created_at']);
        });

        // School-reported payments made outside BomTrato. A report is not money until finance verifies it.
        Schema::create('external_payment_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debt_id')->constrained()->restrictOnDelete();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('reported_amount_cents');
            $table->date('paid_on');
            $table->string('payment_method')->nullable();
            $table->string('evidence_path')->nullable(); // private disk
            $table->string('evidence_original_name')->nullable();
            $table->string('status')->default('pending'); // pending | verified | rejected
            $table->unsignedBigInteger('verified_amount_cents')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();
        });

        // Money movements. Refunds/reversals are separate rows pointing at their parent.
        Schema::create('payment_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_charge_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('external_payment_report_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('parent_transaction_id')->nullable()->constrained('payment_transactions')->restrictOnDelete();
            $table->string('source'); // platform | external
            $table->string('type'); // payment | refund
            $table->string('provider')->nullable();
            $table->string('provider_transaction_id')->nullable();
            $table->unsignedBigInteger('amount_cents'); // always positive; type gives the direction
            $table->unsignedBigInteger('fee_cents')->default(0); // PSP fee, kept for contract-specific treatment
            $table->unsignedBigInteger('unallocated_cents')->default(0); // overpayment awaiting finance decision
            $table->string('status'); // confirmed | settled
            $table->timestamp('paid_at');
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_transaction_id']);
        });

        // Where each centavo went. Negative rows reverse earlier ones on refund; rows are never deleted.
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_transaction_id')->constrained()->restrictOnDelete();
            $table->foreignId('debt_id')->constrained()->restrictOnDelete();
            $table->foreignId('agreement_installment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('debt_installment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('reverses_allocation_id')->nullable()->constrained('payment_allocations')->restrictOnDelete();
            $table->bigInteger('amount_cents'); // signed
            $table->timestamp('created_at')->useCurrent();

            $table->index(['debt_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('payment_transactions');
        Schema::dropIfExists('external_payment_reports');
        Schema::dropIfExists('provider_webhook_events');
        Schema::dropIfExists('payment_charge_items');
        Schema::dropIfExists('payment_charges');
        Schema::dropIfExists('school_payment_accounts');
    }
};
