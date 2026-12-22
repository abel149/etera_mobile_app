<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add missing indexes on heavily-queried columns.
 *
 * These columns are used in WHERE / JOIN clauses thousands of times per day
 * but had no index, forcing full table scans.
 */
return new class extends Migration
{
    public function up(): void
    {
        // --- proformas ---
        Schema::table('proformas', function (Blueprint $table) {
            $table->index(['poster_id', 'status'], 'idx_proformas_poster_status');
            $table->index('car_brand_id', 'idx_proformas_car_brand');
            $table->index('created_at', 'idx_proformas_created_at');
        });

        // --- proforma_applications ---
        Schema::table('proforma_applications', function (Blueprint $table) {
            $table->index(['proforma_id', 'from'], 'idx_apps_proforma_from');
            $table->index('application_by', 'idx_apps_application_by');
        });

        // Add inbox_group index only if the column exists
        if (Schema::hasColumn('proforma_applications', 'inbox_group')) {
            Schema::table('proforma_applications', function (Blueprint $table) {
                $table->index(['proforma_id', 'inbox_group'], 'idx_apps_proforma_inbox_group');
            });
        }

        // --- users ---
        Schema::table('users', function (Blueprint $table) {
            $table->index(['role', 'approved'], 'idx_users_role_approved');
            $table->index('registered_by', 'idx_users_registered_by');
        });

        if (Schema::hasColumn('users', 'parent_insurance_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->index('parent_insurance_id', 'idx_users_parent_insurance');
            });
        }

        // --- paid_users ---
        Schema::table('paid_users', function (Blueprint $table) {
            $table->index(['user_id', 'is_paid'], 'idx_paid_users_user_paid');
        });

        // --- proforma_invoices ---
        Schema::table('proforma_invoices', function (Blueprint $table) {
            $table->index(['is_paid', 'statement_id'], 'idx_invoices_paid_stmt');
        });

        // --- partners: prevent duplicate partner rows ---
        if (Schema::hasTable('partners')) {
            Schema::table('partners', function (Blueprint $table) {
                $table->unique(['insurance_id', 'partner_id'], 'uq_partners_insurance_partner');
            });
        }

        // --- transactions ---
        Schema::table('transactions', function (Blueprint $table) {
            $table->index(['reference_type', 'reference_id'], 'idx_transactions_reference');
        });
    }

    public function down(): void
    {
        Schema::table('proformas', function (Blueprint $table) {
            $table->dropIndex('idx_proformas_poster_status');
            $table->dropIndex('idx_proformas_car_brand');
            $table->dropIndex('idx_proformas_created_at');
        });
        Schema::table('proforma_applications', function (Blueprint $table) {
            $table->dropIndex('idx_apps_proforma_from');
            $table->dropIndex('idx_apps_application_by');
        });
        if (Schema::hasColumn('proforma_applications', 'inbox_group')) {
            Schema::table('proforma_applications', function (Blueprint $table) {
                $table->dropIndex('idx_apps_proforma_inbox_group');
            });
        }
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('idx_users_role_approved');
            $table->dropIndex('idx_users_registered_by');
        });
        if (Schema::hasColumn('users', 'parent_insurance_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex('idx_users_parent_insurance');
            });
        }
        Schema::table('paid_users', function (Blueprint $table) {
            $table->dropIndex('idx_paid_users_user_paid');
        });
        Schema::table('proforma_invoices', function (Blueprint $table) {
            $table->dropIndex('idx_invoices_paid_stmt');
        });
        if (Schema::hasTable('partners')) {
            Schema::table('partners', function (Blueprint $table) {
                $table->dropIndex('uq_partners_insurance_partner');
            });
        }
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex('idx_transactions_reference');
        });
    }
};
