<?php

namespace Tests\Unit;

use App\Services\ClientExcelDatasetImporter;
use Tests\TestCase;

class ClientExcelDatasetImporterTest extends TestCase
{
    public function test_client_workbook_preflight_applies_explicit_omitted_ingredient_policy(): void
    {
        $path = 'C:\\backup-sistem-kasir-buah\\Data_Dummy_Transaksi_Teras_Buah_Fatimah_3_Bulan-v3.xlsx';
        if (! is_file($path)) {
            $this->markTestSkipped('Workbook klien tidak tersedia pada lingkungan test ini.');
        }

        $before = hash_file('sha256', $path);
        $plan = app(ClientExcelDatasetImporter::class)->inspect($path);

        $this->assertSame($before, hash_file('sha256', $path));
        $this->assertSame(22, $plan['counts']['products']);
        $this->assertSame(2506, $plan['counts']['sales']);
        $this->assertSame(5208, $plan['counts']['details']);
        $this->assertSame(87, $plan['counts']['purchases']);
        $this->assertSame(7, $plan['counts']['recipes']);
        $this->assertSame(27, $plan['counts']['production_batches']);
        $this->assertSame(18, $plan['counts']['expenses']);
        $this->assertSame('185109700.00', $plan['totals']['sales']);
        $this->assertSame('102270000.00', $plan['totals']['purchases']);
        $this->assertContains('Gula', $plan['reconciliation']['omitted_known_inputs']);
        $this->assertTrue($plan['posting_allowed']);
        $this->assertTrue($plan['posting_adapter_ready']);
    }

    public function test_client_workbook_builds_deterministic_chronological_event_plan(): void
    {
        $path = 'C:\\backup-sistem-kasir-buah\\Data_Dummy_Transaksi_Teras_Buah_Fatimah_3_Bulan-v3.xlsx';
        if (! is_readable($path)) {
            $this->markTestSkipped('Workbook klien tidak tersedia pada mesin pengujian.');
        }

        $plan = app(ClientExcelDatasetImporter::class)->planEvents($path);
        $this->assertSame(2506, $plan['counts']['sales']);
        $this->assertNotEmpty($plan['events']);
        $sorted = $plan['events'];
        usort($sorted, fn (array $a, array $b): int => [$a['date'], $a['time'], $a['priority'], $a['sequence']] <=> [$b['date'], $b['time'], $b['priority'], $b['sequence']]);
        $this->assertSame($sorted, $plan['events']);
        $this->assertSame('initial_stock', $plan['events'][0]['type']);
        $this->assertSame(0, count(array_filter($plan['events'], fn (array $event): bool => $event['type'] === 'reconciliation_required')));
        $this->assertGreaterThanOrEqual(27, $plan['counts']['source_production']);
        $this->assertGreaterThan(0, $plan['counts']['additional_production']);
        $this->assertTrue($plan['posting_adapter_ready']);
    }
}
