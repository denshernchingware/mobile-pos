<?php
namespace App\Support;

use App\Actions\RecordAuditEvent;
use App\Models\{AuditEvent, ShopSetting, User};
use Database\Seeders\DemoShopSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DemoDatabase
{
    public const OPERATIONAL_TABLES = [
        'products','opening_stock_entries','inventory_movements','stock_receipts','stock_receipt_lines','sales','sale_lines',
        'till_days','cash_movements','operating_expenses','till_closes','stock_counts','stock_adjustments',
        'cash_corrections','posting_reversals','suppliers','purchases','purchase_lines','supplier_payment_entries','purchase_voids',
    ];

    public function seedFreshLocal(): ?array
    {
        $original = realpath(database_path('database.sqlite'));
        $connection=DB::connection();
        if (!app()->environment('local') || $connection->getDriverName() !== 'sqlite' || !$original
            || realpath($connection->getDatabaseName()) !== $original || is_link(database_path('database.sqlite'))) {
            throw new \LogicException('Run this command only in the normal local database/database.sqlite.');
        }
        if (AuditEvent::query()->where('action','demo.seeded')->exists()) {
            return null;
        }
        $this->assertOperationallyEmpty();
        $owner=User::query()->where('email','admin@pos.com')->first();
        if (!$owner?->isOwner()) {
            throw new \LogicException('An active local admin@pos.com owner is required.');
        }

        $backup=database_path('pre-demo-'.now('UTC')->format('Ymd-His').'-'.Str::random(10).'.sqlite');
        if (file_exists($backup) || is_link($backup)) {
            throw new \LogicException('Backup path already exists.');
        }
        $pdo=$connection->getPdo();
        // VACUUM INTO makes a consistent SQLite snapshot, including committed records in a WAL.
        $pdo->exec('VACUUM INTO '.$pdo->quote($backup));
        if (!is_file($backup) || filesize($backup) === 0) {
            throw new \RuntimeException('The pre-demo backup could not be verified. Nothing was seeded.');
        }

        return DB::transaction(function () use ($owner, $backup) {
            ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $this->assertOperationallyEmpty();
            $result=app(DemoShopSeeder::class)->seed($owner);
            $zone=ShopSetting::query()->findOrFail(ShopSetting::ID)->timezone;
            app(RecordAuditEvent::class)->handle($owner,'demo.seeded','shop_settings',ShopSetting::ID,
                now($zone)->toImmutable(),$zone,after:$result);
            return $result + ['backup'=>basename($backup)];
        }, 3);
    }

    private function assertOperationallyEmpty(): void
    {
        foreach (self::OPERATIONAL_TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new \LogicException("Found records in {$table}. No seed was added.");
            }
        }
    }
}
