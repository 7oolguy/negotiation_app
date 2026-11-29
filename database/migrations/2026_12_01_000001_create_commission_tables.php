<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8 — attribution, commission ledger and monthly billing.
 *
 * Manual review first: every confirmed payment allocation gets a pending
 * attribution decision that a finance reviewer must decide, citing the
 * documented collection actions. No automatic attribution rule exists until
 * the commercial terms are defined (BOMTRATO_AGENT_CONTEXT.md §3.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        // One decision per positive allocation (the money actually recovered).
        Schema::create('attribution_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_allocation_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('debt_id')->constrained()->restrictOnDelete();
            $table->foreignId('contract_version_id')->nullable()->constrained()->restrictOnDelete(); // rules in effect on the payment date
            $table->string('status')->default('pending'); // pending | attributed | not_attributed
            $table->unsignedBigInteger('eligible_cents')->nullable(); // commission base chosen by the reviewer
            $table->text('reason')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        // Documented collection work the reviewer relied on.
        Schema::create('attribution_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attribution_decision_id')->constrained()->cascadeOnDelete();
            $table->foreignId('collection_action_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['attribution_decision_id', 'collection_action_id']);
        });

        // Append-only ledger. Refunds and cancelled disputes add negative rows; nothing is edited or deleted.
        Schema::create('commission_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('debt_id')->constrained()->restrictOnDelete();
            $table->foreignId('attribution_decision_id')->constrained()->restrictOnDelete();
            $table->foreignId('contract_version_id')->constrained()->restrictOnDelete();
            $table->foreignId('reverses_entry_id')->nullable()->constrained('commission_entries')->restrictOnDelete();
            $table->string('type'); // commission | reversal
            $table->bigInteger('base_cents'); // signed
            $table->unsignedInteger('rate_bps');
            $table->bigInteger('amount_cents'); // signed
            $table->string('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['school_id', 'created_at']);
        });

        // A disputed commission is held out of invoices until resolved.
        Schema::create('commission_disputes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commission_entry_id')->constrained()->restrictOnDelete();
            $table->string('status')->default('open'); // open | upheld | cancelled
            $table->text('reason');
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        // Monthly invoice per school; (school, period) is unique so a closing can be retried safely.
        Schema::create('commission_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->bigInteger('total_cents');
            $table->string('status')->default('issued'); // issued
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'period_start']);
        });

        // An entry can appear on one invoice only, ever.
        Schema::create('commission_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commission_invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('commission_entry_id')->unique()->constrained()->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_invoice_lines');
        Schema::dropIfExists('commission_invoices');
        Schema::dropIfExists('commission_disputes');
        Schema::dropIfExists('commission_entries');
        Schema::dropIfExists('attribution_evidence');
        Schema::dropIfExists('attribution_decisions');
    }
};
