<?php

namespace Database\Seeders;

use App\Models\AccountingAccount;
use Illuminate\Database\Seeder;

class AccountingAccountSeeder extends Seeder
{
    public static function accounts(): array
    {
        return [
            ['code' => '1000', 'name' => 'Kas Tunai', 'type' => 'asset', 'subtype' => 'cash'],
            ['code' => '1010', 'name' => 'Bank/QRIS', 'type' => 'asset', 'subtype' => 'bank'],
            ['code' => '1100', 'name' => 'Persediaan', 'type' => 'asset', 'subtype' => 'inventory'],
            ['code' => '1200', 'name' => 'Aset Tetap', 'type' => 'asset', 'subtype' => 'fixed_asset'],
            ['code' => '2000', 'name' => 'Utang Supplier', 'type' => 'liability', 'subtype' => 'payable'],
            ['code' => '2010', 'name' => 'Kewajiban Refund', 'type' => 'liability', 'subtype' => 'refund_payable'],
            ['code' => '3000', 'name' => 'Modal Pemilik', 'type' => 'equity', 'subtype' => 'capital'],
            ['code' => '4000', 'name' => 'Penjualan', 'type' => 'revenue', 'subtype' => 'sales'],
            ['code' => '5000', 'name' => 'HPP', 'type' => 'expense', 'subtype' => 'cost_of_goods_sold'],
            ['code' => '6000', 'name' => 'Beban Operasional', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6100', 'name' => 'Beban Barang Rusak', 'type' => 'expense', 'subtype' => 'damaged_goods_expense'],
            ['code' => '6110', 'name' => 'Beban Selisih Stok', 'type' => 'expense', 'subtype' => 'stock_adjustment_expense'],
            ['code' => '4100', 'name' => 'Keuntungan Penyesuaian Persediaan', 'type' => 'revenue', 'subtype' => 'inventory_adjustment_gain'],
        ];
    }

    public function run(): void
    {
        $accounts = self::accounts();

        foreach ($accounts as $account) {
            AccountingAccount::updateOrCreate(['code' => $account['code']], $account + ['is_active' => true]);
        }
    }
}
