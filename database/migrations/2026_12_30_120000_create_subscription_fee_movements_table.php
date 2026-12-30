<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoice_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('pending_billing_id')->nullable()->change();
            $table->foreignId('fee_subscription_id')->nullable()->constrained('subscriptions')->restrictOnDelete();
            $table->decimal('fee_vat_rate', 5, 2)->nullable();
            $table->string('description', 500)->nullable();
        });

        Schema::create('subscription_fee_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cari_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('target_subscription_id')->nullable()->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('transfer_id')->nullable()->constrained('subscription_fee_movements')->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sales_invoice_line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 20);
            $table->bigInteger('amount_cents');
            $table->string('source_contract')->nullable();
            $table->string('target_contract')->nullable();
            $table->string('note', 300)->nullable();
            $table->string('invoice_reference')->nullable();
            $table->timestamp('reverted_at')->nullable();
            $table->timestamps();
            $table->index(['source_subscription_id', 'kind']);
            $table->index(['target_subscription_id', 'kind']);
        });
    }

    public function down(): void
    {
        if (DB::table('subscription_fee_movements')->exists()) {
            throw new \RuntimeException('Satış farkı hareketleri bulunan bir veritabanında bu migration geri alınamaz.');
        }

        Schema::dropIfExists('subscription_fee_movements');
        Schema::table('sales_invoice_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fee_subscription_id');
            $table->dropColumn(['fee_vat_rate', 'description']);
            $table->unsignedBigInteger('pending_billing_id')->nullable(false)->change();
        });
    }
};
