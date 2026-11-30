<?php

namespace App\Console\Commands;

use App\Services\ClientExcelDatasetImporter;
use Illuminate\Console\Command;

class InspectClientExcelDataset extends Command
{
    protected $signature = 'dataset:inspect-client-excel
        {path : Lokasi file XLSX sumber}
        {--json : Tampilkan hasil sebagai JSON}';

    protected $description = 'Audit read-only dan validasi preflight dataset Excel klien';

    public function handle(ClientExcelDatasetImporter $importer): int
    {
        $plan = $importer->inspect($this->argument('path'));
        if ($this->option('json')) {
            $this->line(json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info('Workbook: '.$plan['source']['path']);
            $this->line('SHA-256: '.$plan['source']['sha256']);
            $this->table(array_keys($plan['counts']), [array_values($plan['counts'])]);
            $this->table(array_keys($plan['totals']), [array_values($plan['totals'])]);
            if ($plan['blocking_issues'] === []) {
                $this->info('Preflight lulus; belum ada posting data.');
            } else {
                $this->warn('Posting diblokir oleh safety gate:');
                foreach ($plan['blocking_issues'] as $issue) {
                    $this->line('- '.$issue);
                }
            }
        }

        return self::SUCCESS;
    }
}
