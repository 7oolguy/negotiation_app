<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('contract_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commercial_contract_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();

            // Rate structure
            $table->string('rate_type')->nullable(); // e.g. percentage, fixed, tiered
            $table->unsignedInteger('rate_bps')->nullable(); // basis points (100bps = 1%): administrative collection fee
            $table->unsignedInteger('judicial_rate_bps')->nullable(); // fee once the case is in the judicial stage; null = not defined
            $table->unsignedBigInteger('fixed_fee_cents')->nullable(); // centavos
            $table->json('rate_tiers')->nullable();

            // Fee base and billing rules
            $table->json('eligible_components')->nullable(); // debt components the fee applies to, e.g. ['principal', 'interest', 'fine']
            $table->boolean('fee_on_direct_payments')->default(true); // fee also on payments made straight at the school (open term, see §3.4)
            $table->unsignedTinyInteger('billing_closing_day')->nullable(); // 1..31
            $table->json('approval_rules')->nullable(); // discount/installment limits, manual approval flags

            // Immutable: created_at only (no updated_at, no softDeletes)
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['commercial_contract_id', 'version_number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contract_versions');
    }
};
