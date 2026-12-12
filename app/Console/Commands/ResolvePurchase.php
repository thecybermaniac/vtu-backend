<?php

namespace App\Console\Commands;

use App\Models\Purchase;
use App\Services\PurchaseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ResolvePurchase extends Command
{
    protected $signature = 'purchases:resolve
        {request_id : The purchase reference (ez_...)}
        {action : success (keep the charge) or refund (return the money)}
        {--note= : Why (e.g. "confirmed delivered in the vtu.ng dashboard")}';

    protected $description = 'Manually settle a purchase a human has investigated (usually needs_review)';

    public function handle(PurchaseService $purchases): int
    {
        $purchase = Purchase::query()->where('request_id', $this->argument('request_id'))->first();

        if (! $purchase) {
            $this->error('No purchase with that reference.');

            return self::FAILURE;
        }

        if ($purchase->isFinal()) {
            $this->warn("Already {$purchase->status}; nothing to do.");

            return self::SUCCESS;
        }

        if (! $this->option('note')) {
            $this->error('Please explain the decision with --note="..." (it is kept on the record).');

            return self::FAILURE;
        }

        $after = $purchases->resolveManually($purchase, $this->argument('action'), $this->option('note'));

        Log::warning("[purchases:resolve] {$purchase->request_id} {$this->argument('action')} → {$after->status}. Note: {$this->option('note')}");
        $this->info("{$purchase->request_id} is now {$after->status}.");

        return self::SUCCESS;
    }
}
