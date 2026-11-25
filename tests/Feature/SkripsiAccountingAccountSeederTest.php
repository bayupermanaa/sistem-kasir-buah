<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use Database\Seeders\SkripsiAccountingAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SkripsiAccountingAccountSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_chart_seeder_is_idempotent_and_preserves_existing_2010(): void
    {
        // Migration 000012 provisions the required 2010 account. The safe
        // seeder must preserve that row rather than recreate or overwrite it.
        $existing = AccountingAccount::where('code', '2010')->firstOrFail();

        // Run the seeder in this application/connection so SQLite in-memory
        // keeps the fixture visible across both idempotency passes.
        app(SkripsiAccountingAccountSeeder::class)->run();
        app(SkripsiAccountingAccountSeeder::class)->run();

        $this->assertSame(13, AccountingAccount::query()->count());
        $this->assertSame($existing->id, AccountingAccount::where('code', '2010')->value('id'));
        $this->assertDatabaseHas('accounting_accounts', ['code' => '1100', 'subtype' => 'inventory', 'is_active' => 1]);
        $this->assertDatabaseHas('accounting_accounts', ['code' => '4100', 'subtype' => 'inventory_adjustment_gain', 'is_active' => 1]);
    }
}
