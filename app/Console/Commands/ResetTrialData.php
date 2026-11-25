<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class ResetTrialData extends Command
{
    protected $signature = 'data:reset-trial
        {--execute : Execute the reset instead of showing the dry-run plan}
        {--force : Confirm that the destructive reset is intentional}
        {--confirm= : Must be RESET-TRIAL-DATA when executing}
        {--clear-skripsi-cache : Clear only idempotency keys belonging to the thesis dataset}';

    protected $description = 'Show or execute a guarded reset of trial operational data';

    private const CONFIRMATION = 'RESET-TRIAL-DATA';

    private const SKRIPSI_TRANSACTION_KEYS = [
        'skripsi-sale-aug-01', 'skripsi-sale-aug-02', 'skripsi-sale-aug-03', 'skripsi-sale-aug-04',
        'skripsi-sale-sep-01', 'skripsi-sale-sep-02', 'skripsi-sale-sep-03', 'skripsi-sale-sep-04',
        'skripsi-sale-oct-01', 'skripsi-sale-oct-02', 'skripsi-sale-oct-03', 'skripsi-sale-oct-04',
        'processed-sale-aug-01', 'processed-sale-aug-02', 'processed-sale-aug-03',
        'processed-sale-sep-01', 'processed-sale-sep-02', 'processed-sale-sep-03',
        'processed-sale-oct-01', 'processed-sale-oct-02', 'processed-sale-oct-03',
    ];

    private const DELETE_TABLES = [
        'payable_payments',
        'supplier_payables',
        'transaction_refunds',
        'transaction_voids',
        'inventory_valuation_corrections',
        'stock_opname_correction_items',
        'stock_opname_corrections',
        'stock_opname_items',
        'stock_opnames',
        'production_batch_costs',
        'production_batch_items',
        'production_batches',
        'recipe_items',
        'recipes',
        'journal_lines',
        'journal_entries',
        'transaction_items',
        'transactions',
        'stock_histories',
        'stock_purchases',
        'expenses',
        'assets',
        'inventory_valuation_movements',
        'inventory_valuation_balances',
        'outlet_product_stocks',
        'products',
        'suppliers',
        'categories',
        'units',
        'accounting_period_closures',
    ];

    private const PRESERVED_TABLES = [
        'users',
        'outlets',
        'accounting_accounts',
    ];

    public function handle(): int
    {
        try {
            $this->verifyDatabase();
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('clear-skripsi-cache')) {
            $this->clearSkripsiTransactionCache();
            $this->components->info('Cache idempotency dataset skripsi dibersihkan; cache aplikasi dan session lain dipertahankan.');

            return self::SUCCESS;
        }

        $counts = $this->counts();
        $this->displayPlan($counts);

        if (! $this->option('execute')) {
            $this->components->info('Mode dry-run: tidak ada data yang diubah.');

            return self::SUCCESS;
        }

        if (! $this->option('force') || $this->option('confirm') !== self::CONFIRMATION) {
            $this->components->error('Eksekusi membutuhkan --force dan --confirm='.self::CONFIRMATION.'.');

            return self::FAILURE;
        }

        try {
            DB::transaction(function (): void {
                foreach (self::DELETE_TABLES as $table) {
                    DB::table($table)->delete();
                }

                DB::table('accounting_settings')->update([
                    'cutover_date' => null,
                    'updated_at' => now(),
                ]);
            });
        } catch (\Throwable $exception) {
            $this->components->error('Reset gagal dan transaksi database di-rollback.');

            report($exception);

            return self::FAILURE;
        }

        $this->components->info('Reset data percobaan selesai. Akun, toko, dan daftar akun pembukuan dipertahankan.');

        return self::SUCCESS;
    }

    private function clearSkripsiTransactionCache(): void
    {
        foreach (DB::table('users')->pluck('id') as $userId) {
            foreach (self::SKRIPSI_TRANSACTION_KEYS as $key) {
                Cache::forget('transaction:'.$userId.':'.$key);
            }
        }
    }

    private function verifyDatabase(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Reset data percobaan tidak diizinkan pada environment production.');
        }

        $databaseName = DB::connection()->getDatabaseName();
        if (! app()->environment('testing') && strtolower((string) $databaseName) !== 'sistem_kasir_buah') {
            throw new RuntimeException('Database aktif bukan sistem_kasir_buah; reset dibatalkan.');
        }

        $requiredTables = array_merge(self::DELETE_TABLES, self::PRESERVED_TABLES, ['accounting_settings']);
        $missingTables = array_values(array_filter(
            $requiredTables,
            fn (string $table): bool => ! Schema::hasTable($table),
        ));

        if ($missingTables !== []) {
            throw new RuntimeException('Tabel wajib tidak tersedia: '.implode(', ', $missingTables));
        }
    }

    private function counts(): array
    {
        $counts = [];

        foreach (self::DELETE_TABLES as $table) {
            $counts['delete'][$table] = DB::table($table)->count();
        }

        foreach (self::PRESERVED_TABLES as $table) {
            $counts['preserve'][$table] = DB::table($table)->count();
        }

        $counts['reset']['accounting_settings'] = DB::table('accounting_settings')
            ->whereNotNull('cutover_date')
            ->count();

        return $counts;
    }

    private function displayPlan(array $counts): void
    {
        $this->components->info('Rencana data:reset-trial');
        $this->line('Akan dikosongkan:');

        foreach ($counts['delete'] as $table => $count) {
            $this->line(sprintf('  %-28s %d baris', $table, $count));
        }

        $this->line('Konfigurasi yang di-reset:');
        $this->line(sprintf('  %-28s %d cutover_date akan dikosongkan', 'accounting_settings', $counts['reset']['accounting_settings']));
        $this->line('Dipertahankan:');

        foreach ($counts['preserve'] as $table => $count) {
            $this->line(sprintf('  %-28s %d baris', $table, $count));
        }
    }
}
