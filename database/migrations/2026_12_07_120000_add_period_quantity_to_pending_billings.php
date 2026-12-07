<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pending_billings', function (Blueprint $table): void {
            $table->unsignedInteger('period_quantity')->nullable();
            $table->unsignedInteger('supplier_invoice_quantity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pending_billings', function (Blueprint $table): void {
            $table->dropColumn(['period_quantity', 'supplier_invoice_quantity']);
        });
    }
};
