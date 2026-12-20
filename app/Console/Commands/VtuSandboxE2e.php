<?php

namespace App\Console\Commands;

use App\Exceptions\DailyLimitExceededException;
use App\Exceptions\ServiceUnavailableException;
use App\Models\Purchase;
use App\Models\User;
use App\Services\PurchaseService;
use App\Services\VtuNgV1Client;
use App\Services\WalletService;
use App\Support\CallPacer;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class VtuSandboxE2e extends Command
{
    protected $signature = 'vtu:sandbox-e2e
        {--user= : Existing user id to buy as (default: a "Sandbox Tester" user is created and funded)}
        {--wait=120 : Seconds to wait for the sandbox webhooks to arrive}
        {--poll=3 : Seconds between looks at the database}';

    protected $description = 'End-to-end sandbox test: buy through the real pipeline, then watch the real webhooks settle the orders';

    public function handle(VtuNgV1Client $client, PurchaseService $purchases, CallPacer $pacer): int
    {
        if (! $client->isSandbox()) {
            $this->error('Refusing to run: VTU_BASE_URL is not the sandbox host.');

            return self::FAILURE;
        }

        // This command creates a user and credits a wallet: never on a production database.
        if (app()->environment('production')) {
            $this->error('Refusing to run in the production environment: this command creates a test user and credits their wallet.');

            return self::FAILURE;
        }

        $this->line('Webhook URL the sandbox must be able to reach:  ' . url('/api/webhooks/vtu'));
        $this->line('  → register it in the vtu.ng dashboard (Developer → Webhooks) with the events completed, failed and refunded.');
        $this->line('  → on your own computer, expose it with a tunnel (e.g. `ngrok http 8000`) and register the https address it gives you.');
        if ((string) config('services.vtu.webhook_secret') === '') {
            $this->warn('  VTU_WEBHOOK_SECRET is empty: webhooks will be checked against VTU_API_KEY instead. Set the secret shown in the dashboard.');
        }
        $this->newLine();

        // ── who buys ────────────────────────────────────────────────────
        $user = $this->option('user')
            ? User::find((int) $this->option('user'))
            : User::firstOrCreate(
                ['phone' => '+2349000000001'],
                ['name' => 'Sandbox Tester', 'email' => 'sandbox-tester@example.test', 'password' => Str::random(40)],
            );

        if (! $user) {
            $this->error('No such user.');

            return self::FAILURE;
        }

        if ($user->balance_kobo < 100_000) {
            WalletService::credit($user, 100_000, 'Sandbox test funds', 'sandbox_test', notify: false);
            $user->refresh();
        }

        $before = (int) $user->balance_kobo;
        $this->line("Buying as user #{$user->id}, wallet " . Money::format($before));

        // ── buy: the last 4 digits of the phone choose the sandbox outcome ─
        $cases = [
            'completed' => ['08031234567', Purchase::STATUS_SUCCESS],
            'refunded'  => ['08031230000', Purchase::STATUS_FAILED],
            'stuck'     => ['08031239999', Purchase::STATUS_PENDING],
        ];

        $orders = [];
        foreach ($cases as $label => [$phone, $expected]) {
            try {
                [$p] = $purchases->place($user, 'sbx-e2e-' . Str::lower(Str::random(14)), [
                    'service' => 'airtime', 'provider' => 'mtn', 'customer_ref' => $phone, 'amount_kobo' => 10_000,
                    'description' => "Sandbox test - {$label}", 'service_name' => 'MTN Airtime (sandbox)',
                ]);
            } catch (DailyLimitExceededException|ServiceUnavailableException $e) {
                $this->error("Could not place the {$label} order: " . $e->getMessage());

                return self::FAILURE;
            }

            $orders[$label] = ['id' => $p->id, 'expected' => $expected, 'status' => $p->status, 'phone' => $phone];
            $this->line(sprintf('buy %-9s %s → %-7s ref=%s', $label, $phone, $p->status, $p->vendor_reference ?? '-'));

            if ($p->status === Purchase::STATUS_FAILED) {
                $this->line('    the vendor rejected it: ' . ($p->failure_reason ?? 'no reason given'));
            }
        }

        // ── watch the database while webhooks arrive ─────────────────────
        $wait = max(0, (int) $this->option('wait'));
        $poll = max(0, (int) $this->option('poll'));
        $started = microtime(true);
        $this->newLine();
        $this->line("Waiting up to {$wait}s for the webhooks. Nothing here calls the vendor, so there is no rate limit to worry about.");

        do {
            foreach ($orders as $label => &$o) {
                $now = Purchase::find($o['id'])?->status ?? $o['status'];

                if ($now !== $o['status']) {
                    $this->line(sprintf('  +%ds  %s: %s → %s', round(microtime(true) - $started), $label, $o['status'], $now));
                    $o['status'] = $now;
                }
            }
            unset($o);

            $settled = $orders['completed']['status'] === Purchase::STATUS_SUCCESS
                && $orders['refunded']['status'] === Purchase::STATUS_FAILED;

            if ($settled || microtime(true) - $started >= $wait) {
                break;
            }

            $pacer->pause((float) $poll);
        } while (true);

        // ── verdict ─────────────────────────────────────────────────────
        $this->newLine();
        $ok = true;

        foreach ($orders as $label => $o) {
            $p = Purchase::find($o['id']);
            $good = $p->status === $o['expected'] && ($label !== 'refunded' || $p->refund_transaction_id !== null);
            $ok = $ok && $good;

            $this->line(sprintf('%-9s expected %-8s got %-8s %s', $label, $o['expected'], $p->status, $good ? '✓' : '✗'));
        }

        // completed stays charged, stuck stays held, refunded came back
        $expected = $before - 10_000 - 10_000;
        $actual = (int) $user->fresh()->balance_kobo;
        $walletOk = $actual === $expected;
        $ok = $ok && $walletOk;
        $this->line(sprintf('wallet     expected %s got %s %s', Money::format($expected), Money::format($actual), $walletOk ? '✓' : '✗'));

        if (! $ok) {
            $missing = collect($orders)->filter(fn ($o, $k) => $k !== 'stuck' && $o['status'] === Purchase::STATUS_PENDING)->keys();

            $this->newLine();
            if ($missing->isNotEmpty()) {
                $this->warn('No webhook settled: ' . $missing->implode(', ') . '. Check, in order:');
                $this->line('  1. Is the URL above reachable from the internet? Open it in a browser: a 405 "Method Not Allowed" page means it is.');
                $this->line('  2. Is it registered in the vtu.ng dashboard for SANDBOX, with the completed, failed and refunded events?');
                $this->line('  3. storage/logs/laravel.log: a line "[vtu:webhook] rejected: invalid or missing signature" means the signing key is wrong. Send me that line (it contains no secret).');
                $this->line('  4. Is VTU_WEBHOOK_SECRET the secret shown for that webhook in the dashboard?');
            }
            $this->error('Some checks failed. Do not go live. Send me this output.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('All checks passed: purchase → webhook → settlement works end to end (the stuck order correctly stayed pending).');

        return self::SUCCESS;
    }
}
