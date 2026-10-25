<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $refundAccount = DB::table('accounting_accounts')
            ->where('code', '2010')
            ->first(['id', 'type', 'subtype']);

        if ($refundAccount && ($refundAccount->type !== 'liability' || $refundAccount->subtype !== 'refund_payable')) {
            throw new \RuntimeException('Kode akun 2010 sudah digunakan untuk akun selain Kewajiban Refund.');
        }

        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->foreignId('reversal_of_id')->nullable()->after('created_by')->constrained('journal_entries')->restrictOnDelete();
            $table->index('reversal_of_id');
        });

        Schema::table('accounting_settings', function (Blueprint $table): void {
            $table->date('closed_through_date')->nullable()->after('cutover_date');
        });

        if (! $refundAccount) {
            DB::table('accounting_accounts')->insert([
                'code' => '2010',
                'name' => 'Kewajiban Refund',
                'type' => 'liability',
                'subtype' => 'refund_payable',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('journal_entries', 'reversal_of_id')
            && DB::table('journal_entries')->whereNotNull('reversal_of_id')->exists()) {
            throw new \RuntimeException('Migration accounting void tidak dapat di-rollback setelah jurnal reversal tercatat.');
        }

        if (Schema::hasColumn('accounting_settings', 'closed_through_date')
            && DB::table('accounting_settings')->whereNotNull('closed_through_date')->exists()) {
            throw new \RuntimeException('Migration accounting void tidak dapat di-rollback setelah periode ditutup.');
        }

        Schema::table('accounting_settings', function (Blueprint $table): void {
            $table->dropColumn('closed_through_date');
        });

        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->dropForeign(['reversal_of_id']);
            $table->dropIndex(['reversal_of_id']);
            $table->dropColumn('reversal_of_id');
        });

    }
};
