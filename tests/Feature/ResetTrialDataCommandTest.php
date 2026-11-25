<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResetTrialDataCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_reports_plan_without_changing_preserved_configuration(): void
    {
        $outletId = DB::table('outlets')->insertGetId([
            'name' => 'Toko Uji',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('accounting_settings')->insert([
            'outlet_id' => $outletId,
            'cutover_date' => '2026-10-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('data:reset-trial')
            ->expectsOutputToContain('Mode dry-run')
            ->assertSuccessful();

        $this->assertDatabaseHas('outlets', ['id' => $outletId]);
        $this->assertDatabaseHas('accounting_settings', [
            'outlet_id' => $outletId,
            'cutover_date' => '2026-10-01',
        ]);
    }

    public function test_execute_requires_explicit_confirmation(): void
    {
        $this->artisan('data:reset-trial --execute')
            ->expectsOutputToContain('--force')
            ->assertFailed();
    }

    public function test_skripsi_cache_cleanup_only_removes_dataset_idempotency_keys(): void
    {
        $outletId = DB::table('outlets')->insertGetId([
            'name' => 'Toko Cache Uji',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $userId = DB::table('users')->insertGetId([
            'name' => 'Owner Cache Uji',
            'username' => 'owner-cache-uji',
            'email' => 'owner-cache-uji@example.test',
            'password' => 'hashed',
            'role' => 'owner',
            'outlet_id' => $outletId,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Cache::put('transaction:'.$userId.':skripsi-sale-aug-01', 'stale', 600);
        Cache::put('transaction:'.$userId.':normal-sale-001', 'keep', 600);

        $this->artisan('data:reset-trial --clear-skripsi-cache')
            ->assertSuccessful();

        $this->assertFalse(Cache::has('transaction:'.$userId.':skripsi-sale-aug-01'));
        $this->assertTrue(Cache::has('transaction:'.$userId.':normal-sale-001'));
    }
}
