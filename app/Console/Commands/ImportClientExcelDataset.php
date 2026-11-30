<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\User;
use App\Services\ClientExcelDatasetImporter;
use App\Services\ClientExcelDatasetPostingAdapter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ImportClientExcelDataset extends Command
{
    protected $signature = 'dataset:import-client-excel
        {path}
        {--connection=mysql : Existing Laravel connection to use}
        {--confirm-testing-import : Explicit confirmation that the target is an isolated testing database}
        {--keep : Keep the imported records instead of rolling the outer transaction back}';
    protected $description = 'Import the client Excel dataset through official application services';

    public function handle(ClientExcelDatasetImporter $importer, ClientExcelDatasetPostingAdapter $adapter): int
    {
        if (! $this->option('confirm-testing-import')) {
            $this->error('Import membutuhkan --confirm-testing-import.');
            return self::FAILURE;
        }

        $connection = (string) $this->option('connection');
        config(['database.default' => $connection]);
        DB::purge($connection);
        $database = DB::connection($connection)->selectOne('select database() as name');
        $databaseName = (string) ($database->name ?? '');
        if ($databaseName === '' || in_array(strtolower($databaseName), ['sistem_kasir_buah', 'sistem_kasir_buah_demo'], true)) {
            $this->error('Import ditolak: koneksi bukan database testing terisolasi.');
            return self::FAILURE;
        }

        $plan = $importer->planEvents($this->argument('path'));
        $outlet = Outlet::query()->first();
        $owner = User::query()->where('role', 'owner')->where('is_active', true)->first();
        if (! $outlet || ! $owner) {
            throw ValidationException::withMessages(['fixture' => 'Fixture outlet dan Owner wajib tersedia pada database testing.']);
        }

        $started = microtime(true);
        DB::beginTransaction();
        try {
            $master = $adapter->postMasterAndOpening($owner, $outlet, $plan);
            $posted = $adapter->postOperationalPlan($owner, $outlet, $plan, $master);
            if ($this->option('keep')) {
                DB::commit();
            } else {
                DB::rollBack();
            }
            $this->info(json_encode([
                'database' => $databaseName,
                'posted' => $posted,
                'rolled_back' => ! $this->option('keep'),
                'duration_seconds' => round(microtime(true) - $started, 3),
            ], JSON_PRETTY_PRINT));
            return self::SUCCESS;
        } catch (\Throwable $exception) {
            DB::rollBack();
            $this->error(get_class($exception).': '.$exception->getMessage());
            if ($this->output->isVerbose()) {
                $this->line($exception->getTraceAsString());
            }
            return self::FAILURE;
        }
    }
}
