<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ModulesShoppingComplex\Billing\Models\CoinLedgerEntry;
use ModulesShoppingComplex\Billing\Models\CoinPurchase;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(CoinLedgerEntry::getTableName(), function (Blueprint $table) {
            $table->index(['reference_type', 'reference_id', 'type']);
        });

        Schema::table(CoinPurchase::getTableName(), function (Blueprint $table) {
            $table->index(['status', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::table(CoinLedgerEntry::getTableName(), function (Blueprint $table) {
            $table->dropIndex(['reference_type', 'reference_id', 'type']);
        });

        Schema::table(CoinPurchase::getTableName(), function (Blueprint $table) {
            $table->dropIndex(['status', 'paid_at']);
        });
    }
};
