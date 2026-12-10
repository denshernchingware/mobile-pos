<?php

use App\Support\DemoDatabase;
use Illuminate\Foundation\Inspiring;

Artisan::command('pos:seed-demo', function (DemoDatabase $demo) {
    try {
        $result=$demo->seedFreshLocal();
    } catch (\LogicException|\RuntimeException $e) {
        $this->error($e->getMessage());
        return 1;
    }
    if (!$result) {
        $this->info('The demo fixture was already added. No records changed.');
        return 0;
    }
    $this->info("Seeded {$result['transaction_count']} fictional transactions from {$result['from']} through {$result['to']}.");
    $this->info('Sale IDs: '.implode(', ', $result['sales']));
    $this->info('Private backup: database/'.$result['backup']);
    return 0;
})->purpose('Populate an empty local POS database with fictional records after taking a consistent backup');
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
