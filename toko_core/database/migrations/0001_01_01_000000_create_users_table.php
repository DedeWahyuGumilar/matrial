<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Section 1: Multi-Toko (Cabang), Pengguna, & Hak Akses (Tables 1-3 + Sessions)
     */
    public function up(): void
    {
        // 1. branches
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->string('receipt_header_name', 100);
            $table->text('receipt_address');
            $table->string('receipt_phone', 30)->nullable();
            $table->text('receipt_footer_text')->nullable();
            $table->unsignedTinyInteger('thermal_paper_width')->default(58);
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE branches ADD CONSTRAINT chk_branches_paper_width CHECK (thermal_paper_width IN (58, 80))');
        }

        // 2. users
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('full_name', 100);
            $table->string('username', 50)->unique();
            $table->string('password_hash', 255);
            $table->string('pin_code_hash', 255)->nullable();
            $table->enum('role', ['OWNER', 'ADMIN_GUDANG', 'KASIR', 'SUPIR'])->default('KASIR');
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
        });

        // 3. user_branches
        Schema::create('user_branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
            $table->boolean('is_default')->default(true);

            $table->unique(['user_id', 'branch_id'], 'uq_user_branch');
            $table->foreign('user_id', 'fk_ub_user')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('branch_id', 'fk_ub_branch')->references('id')->on('branches')->cascadeOnDelete();
        });

        // Laravel Session Infrastructure (required for active_branch_id session scoping)
        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('user_branches');
        Schema::dropIfExists('users');
        Schema::dropIfExists('branches');
    }
};
