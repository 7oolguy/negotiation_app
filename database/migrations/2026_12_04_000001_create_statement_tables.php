<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prestação de contas (flowchart module 10). The school keeps all recovered
 * money; each month it owes the office the fees on those recoveries plus the
 * expenses it authorized. Closing a month freezes that account.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Costs the office paid for a school (court fees, notary, postage), reimbursed on the statement.
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('debt_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('description');
            $table->unsignedBigInteger('amount_cents');
            $table->date('incurred_on'); // decides the statement month
            $table->text('authorization'); // who authorized it and how (contract clause, school e-mail...)
            $table->string('evidence_path')->nullable(); // private disk
            $table->string('evidence_original_name')->nullable();
            $table->foreignId('statement_id')->nullable(); // set when its month is closed (FK added below)
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes(); // removable only while its month is open

            $table->index(['school_id', 'incurred_on']);
        });

        // A closed month: totals and line detail frozen as they were.
        Schema::create('statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->date('period_start');
            $table->unsignedBigInteger('received_cents');
            $table->unsignedBigInteger('negotiated_cents');
            $table->bigInteger('fee_cents'); // signed: refunds in the month reduce it
            $table->unsignedBigInteger('expenses_cents');
            $table->bigInteger('total_due_cents'); // fee + expenses: what the school owes the office
            $table->json('lines'); // receipts with base, rate and fee, as calculated at closing
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at');
            $table->timestamps();

            $table->unique(['school_id', 'period_start']);
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreign('statement_id')->references('id')->on('statements')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('expenses', fn (Blueprint $table) => $table->dropForeign(['statement_id']));
        Schema::dropIfExists('statements');
        Schema::dropIfExists('expenses');
    }
};
