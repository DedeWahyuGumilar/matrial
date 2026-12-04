<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Section 8: Buku Besar Arus Kas Terpisah per Cabang / Cash Ledger (Table 35)
     */
    public function up(): void
    {
        // 35. cash_transactions
        Schema::create('cash_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('financial_account_id');
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->enum('transaction_type', ['IN', 'OUT']);
            $table->enum('category', [
                'SALES_CASH',
                'AR_PAYMENT',
                'SUPPLIER_PAYMENT',
                'UNLOADING_EXPENSE',
                'CONTRACTOR_PAYOUT',
                'SALES_REFUND',
                'OPERATIONAL_EXPENSE',
                'OWNER_DRAW_INJECT',
            ]);
            $table->decimal('amount', 15, 2);
            $table->decimal('balance_after', 15, 2);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at')->useCurrent();

            $table->index(['branch_id', 'financial_account_id', 'created_at'], 'idx_ct_branch_acc');
            $table->foreign('branch_id', 'fk_ct_branch')->references('id')->on('branches');
            $table->foreign('financial_account_id', 'fk_ct_account')->references('id')->on('financial_accounts');
            $table->foreign('cashier_shift_id', 'fk_ct_shift')->references('id')->on('cashier_shifts');
            $table->foreign('created_by', 'fk_ct_user')->references('id')->on('users');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE cash_transactions ADD CONSTRAINT chk_ct_amount CHECK (amount > 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cash_transactions');
    }
};
