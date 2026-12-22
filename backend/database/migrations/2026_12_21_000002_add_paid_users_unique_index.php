<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prevent duplicate commission records on paid_users.
 * The idempotency guard in ProformaVerificationService uses an exists()
 * check, which is a TOCTOU race under concurrency. This unique index
 * ensures the DB enforces it too.
 *
 * Because application_id can be NULL (operator/others commissions),
 * MySQL 8+ treats NULLs as distinct in UNIQUE indexes. For those rows
 * the app-level guard still applies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paid_users', function (Blueprint $table) {
            $table->unique(
                ['user_id', 'proforma_id', 'application_id'],
                'uq_paid_users_user_proforma_app'
            );
        });
    }

    public function down(): void
    {
        Schema::table('paid_users', function (Blueprint $table) {
            $table->dropUnique('uq_paid_users_user_proforma_app');
        });
    }
};
