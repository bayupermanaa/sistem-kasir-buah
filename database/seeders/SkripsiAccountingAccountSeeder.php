<?php

namespace Database\Seeders;

use App\Models\AccountingAccount;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Safe, non-destructive Chart of Accounts preparation for the thesis dataset.
 */
class SkripsiAccountingAccountSeeder extends Seeder
{
    public function run(): void
    {
        $this->assertSafeEnvironment();

        DB::transaction(function (): void {
            foreach (AccountingAccountSeeder::accounts() as $definition) {
                $account = AccountingAccount::query()->where('code', $definition['code'])->first();

                if ($account) {
                    $matches = collect($definition)->every(
                        fn (mixed $value, string $field): bool => (string) $account->{$field} === (string) $value
                    );

                    if (! $matches || ! $account->is_active) {
                        throw new \RuntimeException('Akun '.$definition['code'].' sudah ada tetapi atributnya berbeda atau tidak aktif. Seeder tidak menimpa akun.');
                    }

                    continue;
                }

                AccountingAccount::create($definition + ['is_active' => true]);
            }
        });
    }

    private function assertSafeEnvironment(): void
    {
        $database = strtolower((string) config('database.connections.'.config('database.default').'.database'));
        $environment = (string) app()->environment();
        $confirmation = getenv('SKRIPSI_DEMO_SEEDER_CONFIRMED');
        $confirmation = $confirmation === false ? env('SKRIPSI_DEMO_SEEDER_CONFIRMED') : $confirmation;

        if ($database === 'sistem_kasir_buah') {
            if ($environment !== 'local' || strtolower((string) $confirmation) !== 'true') {
                throw new \RuntimeException('Chart of Accounts skripsi pada database utama memerlukan APP_ENV=local dan konfirmasi eksplisit.');
            }

            return;
        }

        if (! in_array($environment, ['testing', 'demo'], true) || $database === '') {
            throw new \RuntimeException('Seeder akun skripsi hanya boleh dijalankan pada database testing/demo atau database utama dengan konfirmasi.');
        }
    }
}
