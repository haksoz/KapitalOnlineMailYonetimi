<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pending_billings', function (Blueprint $table): void {
            $table->decimal('applied_fee_difference_tl', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pending_billings', function (Blueprint $table): void {
            $table->dropColumn('applied_fee_difference_tl');
        });
    }
};
