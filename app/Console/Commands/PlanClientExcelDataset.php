<?php

namespace App\Console\Commands;

use App\Services\ClientExcelDatasetImporter;
use Illuminate\Console\Command;

class PlanClientExcelDataset extends Command
{
    protected $signature = 'dataset:plan-client-excel {path} {--json}';
    protected $description = 'Build a chronological, side-effect-free client Excel event plan';

    public function handle(ClientExcelDatasetImporter $importer): int
    {
        $result = $importer->planEvents($this->argument('path'));
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info('Event plan generated: '.count($result['events']).' events.');
            $this->table(['Type', 'Count'], collect($result['events'])->countBy('type')->map(fn ($count, $type) => [$type, $count])->values()->all());
        }
        return self::SUCCESS;
    }
}
