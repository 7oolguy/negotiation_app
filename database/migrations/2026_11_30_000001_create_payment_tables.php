<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payments (flowchart module 6): recorded by hand or imported, never pulled
 * from a payment provider. All money is the school's: the office never holds
 * it, so a payment only says how it was paid, not who keeps it.
 *
 *   reported  -> confirmed | rejected   (proof alone is not confirmation)
 *   confirmed -> refunded               (authorized, with a reason)
 *
 * Only a confirmed payment is money: it is spread over installments in
 * payment_allocations. A refund adds negative allocation rows; nothing is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debt_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount_cents'); // as reported; corrected on confirmation if the check found another value
            $table->date('paid_on');
            $table->string('method')->nullable(); // pix | boleto | transferencia | dinheiro | cartao | outro
            $table->string('paid_via'); // collection (through the collection channel) | school (straight at the school)
            $table->string('case_stage')->nullable(); // stage of the case when confirmed: picks the fee rate (administrative or judicial)
            $table->string('status')->default('reported'); // reported | confirmed | rejected | refunded
            $table->unsignedBigInteger('unallocated_cents')->default(0); // overpayment beyond what the debt still owed
            $table->string('evidence_path')->nullable(); // private disk
            $table->string('evidence_original_name')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable(); // how it was checked, or why it was rejected
            $table->foreignId('refunded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('refunded_at')->nullable();
            $table->text('refund_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        // Where each confirmed centavo went. Negative rows reverse earlier ones on refund.
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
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
        Schema::dropIfExists('payments');
    }
};
