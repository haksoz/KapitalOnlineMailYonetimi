<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quote_number_sequences', function (Blueprint $table) {
            $table->string('series', 7)->primary();
            $table->unsignedInteger('last_number')->default(0);
        });

        Schema::table('quotes', function (Blueprint $table) {
            $table->foreignId('source_quote_version_id')->nullable()->constrained('quote_versions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_quote_version_id');
        });

        Schema::dropIfExists('quote_number_sequences');
    }
};
