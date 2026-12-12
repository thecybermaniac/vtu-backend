<?php

namespace App\Console\Commands;

use App\Services\PurchaseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReconcilePurchases extends Command
{
    protected $signature = 'purchases:reconcile {--limit=100 : Maximum orders to process per pass}';

    protected $description = 'Requery purchases with an unknown outcome, settle them, and escalate the stuck ones';

    public function handle(PurchaseService $purchases): int
    {
        $stats = $purchases->reconcile((int) $this->option('limit'));

        $summary = collect($stats)->map(fn ($n, $k) => "{$k}={$n}")->implode(' ');
        $this->info($summary);

        if (array_sum($stats) > 0) {
            Log::info("[purchases:reconcile] {$summary}");
        }

        return self::SUCCESS;
    }
}
