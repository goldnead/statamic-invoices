<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // Zero keeps legacy documents and ordinary invoices unique even on
            // databases that allow several NULLs in a unique key.
            $table->unsignedBigInteger('payment_refund_id')->default(0);
            $table->unique(['payment_id', 'kind', 'payment_refund_id'], 'invoices_per_refund');
        });
        // MySQL needs a replacement leading payment_id index for the FK first.
        Schema::table('invoices', fn (Blueprint $table) => $table->dropUnique(['payment_id', 'kind']));
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_item_id')->nullable();
            $table->text('tax_reason')->nullable();
            $table->json('tax_notes')->nullable();
        });
        Schema::create('invoice_refund_reviews', function (Blueprint $table) {
            $table->foreignId('payment_id')->primary()->constrained('payments')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // DDL can commit implicitly. Check both credits and counter-invoices first.
        if (DB::table('invoices')->whereNotNull('payment_id')->groupBy('payment_id', 'kind')
            ->select('payment_id', 'kind')->havingRaw('COUNT(*) > 1')->exists()
            || DB::table('invoices')->where('payment_refund_id', '>', 0)->exists()
            || DB::table('invoice_items')->whereNotNull('payment_item_id')->orWhereNotNull('tax_reason')->orWhereNotNull('tax_notes')->exists()
            || DB::table('invoice_refund_reviews')->exists()) {
            throw new RuntimeException(__('invoices::messages.rollback_refunds'));
        }
        Schema::table('invoices', fn (Blueprint $table) => $table->unique(['payment_id', 'kind']));
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique('invoices_per_refund');
            $table->dropColumn('payment_refund_id');
        });
        Schema::table('invoice_items', fn (Blueprint $table) => $table->dropColumn(['payment_item_id', 'tax_reason', 'tax_notes']));
        Schema::drop('invoice_refund_reviews');
    }
};
