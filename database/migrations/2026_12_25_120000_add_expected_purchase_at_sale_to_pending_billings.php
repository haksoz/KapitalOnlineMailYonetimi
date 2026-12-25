<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pending_billings', function (Blueprint $table): void {
            $table->decimal('expected_alis_at_sale_tl', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pending_billings', function (Blueprint $table): void {
            $table->dropColumn('expected_alis_at_sale_tl');
        });
    }
};
