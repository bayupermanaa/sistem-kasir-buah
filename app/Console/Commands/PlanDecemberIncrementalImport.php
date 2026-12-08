<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\User;
use App\Services\DecemberIncrementalImportAdapter;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PlanDecemberIncrementalImport extends Command
{
    protected $signature = 'dataset:plan-december-incremental
        {path : Lokasi workbook Desember v6}
        {--connection=mysql : Nama koneksi Laravel yang sudah terisolasi}
        {--database= : Nama database override untuk koneksi runtime}
        {--as-of= : Tanggal terakhir yang boleh dianggap aktual, format Y-m-d}
        {--simulate-reconciliation : Tambahkan event hipotetis minimum tanpa menulis database}
        {--post-simulation : Posting skenario hipotetis ke database simulation terisolasi}
        {--confirm-simulation= : Wajib CONFIRM-DECEMBER-SIMULATION untuk posting}
        {--json : Tampilkan rencana sebagai JSON}';

    protected $description = 'Dry-run incremental import workbook Desember tanpa posting data';

    public function handle(DecemberIncrementalImportAdapter $adapter): int
    {
        $connection = (string) $this->option('connection');
        if ($this->option('database')) {
            config(["database.connections.{$connection}.database" => (string) $this->option('database')]);
        }
        config(['database.default' => $connection]);
        // The isolated runner must not depend on developer filesystem cache or logs.
        config(['cache.default' => 'array', 'logging.default' => 'stderr']);
        DB::purge($connection);
        $database = (string) (DB::connection($connection)->selectOne('select database() as name')->name ?? '');
        if ($database === '' || in_array(strtolower($database), ['sistem_kasir_buah', 'sistem_kasir_buah_demo'], true)) {
            $this->error('Dry-run ditolak: koneksi bukan database staging terisolasi.');
            return self::FAILURE;
        }

        $asOf = $this->option('as-of') ?: Carbon::today(config('app.timezone'))->toDateString();
        $plan = $adapter->plan($this->argument('path'), Outlet::query()->first(), $asOf);
        $simulation = null;
        if ($this->option('simulate-reconciliation')) {
            $simulation = $adapter->simulationPlan($plan, Outlet::query()->firstOrFail());
            $plan['simulation'] = $simulation;
            if ($this->option('post-simulation')) {
                $plan['events'] = $simulation['events'];
                $plan['posting_allowed'] = $simulation['posting_allowed'];
                $owner = User::query()->where('role', 'owner')->where('outlet_id', Outlet::query()->firstOrFail()->id)->firstOrFail();
                $posted = $adapter->postSimulation($owner, Outlet::query()->firstOrFail(), $plan, $database, (string) $this->option('confirm-simulation'));
                $this->info('Posting simulasi selesai: '.json_encode($posted, JSON_UNESCAPED_UNICODE));
            }
        }
        if ($this->option('json')) {
            $this->line(json_encode(['database' => $database, 'plan' => $plan], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info('Database staging: '.$database);
            $this->table(['Metric', 'Value'], collect($plan['counts'])->map(fn ($value, $key): array => [$key, $value])->values()->all());
            $this->line('Produk baru: '.implode(', ', $plan['mapping']['new_product_codes']));
            $this->line('Pending pengeluaran: '.count($plan['expenses']['pending']));
            $this->line('Dilewati: '.count($plan['expenses']['skipped']));
            if ($simulation !== null) {
                $this->info('Skenario rekonsiliasi simulasi: '.count($simulation['simulation_events']).' event tambahan; posting_allowed='.( $simulation['posting_allowed'] ? 'true' : 'false'));
                foreach ($simulation['assumptions'] as $assumption) $this->line('- '.$assumption);
            }
            if ($plan['stock_projection']['negative_details'] !== []) {
                $this->table(
                    ['Kode', 'Produk', 'Tanggal', 'Event', 'Referensi', 'Tersedia', 'Dibutuhkan', 'Kurang', 'Satuan', 'Penyebab'],
                    array_map(fn (array $issue): array => [
                        $issue['code'], $issue['name'], $issue['date'].' '.$issue['time'], $issue['event_type'],
                        $issue['source_reference'], $issue['available_before'], $issue['required'], $issue['shortage'], $issue['unit'], $issue['cause'],
                    ], $plan['stock_projection']['negative_details'])
                );
            }
            if ($plan['blocking_issues'] === []) $this->info('Dry-run lulus; belum ada posting data.');
            else {
                $this->warn('Posting diblokir:');
                foreach ($plan['blocking_issues'] as $issue) $this->line('- '.$issue);
            }
        }

        return self::SUCCESS;
    }
}
