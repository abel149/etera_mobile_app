<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // 2026_06_28_000001_add_insurance_agent_to_role_enum re-ALTERed the
        // role enum and dropped 'employee'/'others' that 2026_04_17 added.
        // This restores 'employee' as the final enum state.
        DB::statement("
            ALTER TABLE users
            MODIFY COLUMN role ENUM(
                'superadmin',
                'admin',
                'manager',
                'operator',
                'business_owner',
                'insurance',
                'insurance_agent',
                'shop',
                'garage',
                'marketer',
                'individual',
                'accountant',
                'employee'
            ) DEFAULT 'operator'
        ");
    }

    public function down(): void
    {
        DB::statement("
            UPDATE users SET role = 'operator' WHERE role = 'employee'
        ");

        DB::statement("
            ALTER TABLE users
            MODIFY COLUMN role ENUM(
                'superadmin',
                'admin',
                'manager',
                'operator',
                'business_owner',
                'insurance',
                'insurance_agent',
                'shop',
                'garage',
                'marketer',
                'individual',
                'accountant'
            ) DEFAULT 'operator'
        ");
    }
};
