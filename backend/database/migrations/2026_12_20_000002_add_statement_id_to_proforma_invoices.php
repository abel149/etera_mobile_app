<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proforma_invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('statement_id')->nullable()->after('is_paid');
            $table->index(['statement_id', 'is_paid']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('proforma_invoices', function (Blueprint $table) {
            $table->dropIndex(['statement_id', 'is_paid']);
            $table->dropIndex(['created_at']);
            $table->dropColumn('statement_id');
        });
    }
};
