<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table): void {
            $table->string('type', 20)->default('weight')->after('symbol');
            $table->index('type');
        });

        DB::table('units')
            ->where(function ($query): void {
                $query->whereIn(DB::raw('LOWER(name)'), ['gelas', 'kotak', 'pieces', 'pcs', 'box', 'cup'])
                    ->orWhereIn(DB::raw('LOWER(symbol)'), ['gelas', 'kotak', 'pcs', 'box', 'cup']);
            })
            ->update(['type' => 'count']);

        Schema::table('transaction_items', function (Blueprint $table): void {
            $table->string('unit_name_snapshot')->nullable()->after('product_id');
            $table->string('unit_symbol_snapshot')->nullable()->after('unit_name_snapshot');
            $table->string('unit_type_snapshot', 20)->nullable()->after('unit_symbol_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('transaction_items', function (Blueprint $table): void {
            $table->dropColumn(['unit_name_snapshot', 'unit_symbol_snapshot', 'unit_type_snapshot']);
        });

        Schema::table('units', function (Blueprint $table): void {
            $table->dropIndex(['type']);
            $table->dropColumn('type');
        });
    }
};
