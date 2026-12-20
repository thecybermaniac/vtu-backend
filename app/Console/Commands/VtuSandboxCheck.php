<?php

namespace App\Console\Commands;

use App\Models\Purchase;
use App\Services\VtuNgV1Client;
use App\Services\VtuNgV1Gateway;
use App\Support\CallPacer;
use App\Support\VendorOutcome;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class VtuSandboxCheck extends Command
{
    protected $signature = 'vtu:sandbox-check
        {--wait=5 : Seconds to wait after buying before the first status check}
        {--interval=15 : Seconds between status checks}
        {--timeout=120 : How long to keep checking for an order to reach its final state}';

    protected $description = 'Exercise the vtu.ng v1 integration against the SANDBOX and report whether it behaves as the adapter expects';

    private CallPacer $pacer;
    private float $started;

    public function handle(VtuNgV1Client $client, VtuNgV1Gateway $gateway): int
    {
        // Hard stop: this command buys things. It must never touch the live API.
        if (! $client->isSandbox()) {
            $this->error('Refusing to run: VTU_BASE_URL is not the sandbox host.');
            $this->line('Set VTU_BASE_URL=https://sandbox.vtu.ng/v1 and a vtu_sk_test_ key in VTU_API_KEY, then retry.');

            return self::FAILURE;
        }

        // Sandbox keys allow 10 requests a minute; stay one under it.
        $this->pacer = app(CallPacer::class);
        $this->started = microtime(true);
        $this->info('Sandbox keys allow 10 requests/minute; calls are paced to stay under that, so the whole check takes 2 to 3 minutes. It is not frozen while it waits; you will see a line per check.');
        $ok = true;

        // 1–2. Read endpoints.
        $this->pace();
        $catalog = $client->request('GET', '/bills/catalog');
        $this->line(sprintf('catalog ............ HTTP %d, %d bill types', $catalog['status'], is_array($catalog['body']['data'] ?? null) ? count($catalog['body']['data']) : 0));
        $ok = $ok && $catalog['status'] === 200;

        $this->pace();
        $plans = $client->request('GET', '/bills/data-plans', ['network' => 'mtn']);
        $first = $plans['body']['data'][0] ?? ($plans['body']['data']['plans'][0] ?? null);
        $this->line(sprintf('data-plans (mtn) ... HTTP %d, first plan: %s', $plans['status'], $first ? json_encode($first) : 'n/a'));
        $ok = $ok && $plans['status'] === 200;

        // 3–5. Purchases. The LAST 4 DIGITS of the phone choose the outcome, and airtime numbers are
        // checked against the network's prefixes, so these use a real MTN prefix (0803).
        $cases = [
            'completed' => ['08031234567', VendorOutcome::SUCCESS],
            'refunded'  => ['08031230000', VendorOutcome::FAILED],
            'stuck'     => ['08031239999', VendorOutcome::PENDING],
        ];

        $orders = [];
        foreach ($cases as $label => [$phone, $expected]) {
            $p = new Purchase([
                'service' => 'airtime', 'provider' => 'mtn', 'customer_ref' => $phone, 'amount_kobo' => 10_000,
                'request_id' => 'ez_sandbox_' . Str::lower(Str::random(12)), 'submitted_at' => now(),
            ]);

            $this->pace();
            $outcome = $gateway->purchase($p);
            $p->vendor_reference = $outcome->reference;
            $orders[$label] = ['p' => $p, 'first' => $outcome, 'expected' => $expected, 'final' => null, 'trail' => []];

            $good = $outcome->status === VendorOutcome::PENDING && $outcome->reference !== null;
            $this->line(sprintf('buy airtime %-9s → %-7s ref=%s %s', $label, $outcome->status, $outcome->reference ?? '-', $good ? '✓ (processing, as documented)' : '✗ expected processing + a reference'));

            if (! $good) {
                $this->line('    vendor said: ' . $this->describe($gateway->lastExchange));
                foreach ($this->hints($gateway->lastExchange) as $hint) {
                    $this->line("    → {$hint}");
                }
            }

            $ok = $ok && $good;
        }

        // 6–8. Follow each accepted order to its final state, politely.
        $this->newLine();
        $this->line(sprintf(
            'Now following the orders until they finish: first look after %ds, then every %ds, for up to %ds. This is the slow part; each line below is one check.',
            max(0, (int) $this->option('wait')),
            max(0, (int) $this->option('interval')),
            max(0, (int) $this->option('timeout')),
        ));
        $this->pacer->pause((float) max(0, (int) $this->option('wait')));
        $ok = $this->followOrders($orders, $gateway) && $ok;

        // 9. Idempotency: the same order again must return the SAME transaction.
        $firstOutcome = $orders['completed']['first'];
        if ($firstOutcome->reference === null) {
            $this->line('idempotent replay ... skipped: the first purchase was not accepted');
            $ok = false;
        } else {
            $this->pace();
            $replay = $gateway->purchase($orders['completed']['p']);
            $same = $replay->reference !== null && $replay->reference === $firstOutcome->reference;
            $this->line(sprintf('idempotent replay ... %s', $same ? '✓ same transaction returned' : '✗ a different transaction was created'));
            $ok = $ok && $same;
        }

        $this->newLine();
        $ok
            ? $this->info('All checks passed: the adapter matches the sandbox.')
            : $this->error('Some checks failed. Do not go live. Send me this output.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** Wait if needed to stay under the sandbox rate limit, and say so instead of looking frozen. */
    private function pace(): void
    {
        $waited = $this->pacer->beforeCall();

        if ($waited >= 1) {
            $this->line(sprintf('    (pausing %ds to stay under the sandbox limit of 10 requests a minute)', round($waited)));
        }
    }

    private function elapsed(): int
    {
        return (int) round(microtime(true) - $this->started);
    }

    /**
     * Poll the orders that should finish (completed / refunded) until they do or
     * the timeout passes, then check the "stuck" one once to confirm it stays pending.
     *
     * @param array<string,array<string,mixed>> $orders
     */
    private function followOrders(array &$orders, VtuNgV1Gateway $gateway): bool
    {
        $ok = true;
        $timeout = max(0, (int) $this->option('timeout'));
        $interval = max(0, (int) $this->option('interval'));
        $deadline = microtime(true) + $timeout;

        $notPersisted = false;
        $waiting = array_keys(array_filter($orders, fn ($o) => $o['first']->reference !== null && $o['expected'] !== VendorOutcome::PENDING));

        do {
            $round = [];

            foreach ($waiting as $i => $label) {
                $o = &$orders[$label];

                $this->pace();
                $outcome = $gateway->requery($o['p']);
                $seen = $gateway->lastExchange['status'] ?? ($gateway->lastExchange['error_code'] ?? 'HTTP ' . ($gateway->lastExchange['http'] ?? '?'));
                $o['trail'][] = sprintf('+%ds %s', $this->elapsed(), $seen);
                $round[] = "{$label}: {$seen}";

                // vtu.ng does not store sandbox transactions, so a lookup there is always a 404.
                // Waiting longer cannot help: stop at once instead of polling for minutes.
                if ($this->isNotPersisted($gateway->lastExchange)) {
                    $notPersisted = true;
                    unset($o);
                    break 2;
                }

                if ($outcome->status !== VendorOutcome::PENDING) {
                    $o['final'] = $outcome;
                    unset($waiting[$i]);
                }
                unset($o);
            }

            $this->line(sprintf('  +%ds  %s', $this->elapsed(), implode('   ', $round)) . ($waiting === [] ? '   → all finished' : ''));

            if ($waiting === [] || microtime(true) >= $deadline) {
                break;
            }

            $this->pacer->pause((float) $interval);
        } while (true);

        if ($notPersisted) {
            $this->newLine();
            $this->info('ℹ The sandbox says it does not store transactions, so status lookups cannot be tested here:');
            $this->line('    ' . $this->describe($gateway->lastExchange));
            $this->line('  This is expected, not a failure. In the sandbox the final outcome (completed, refunded or stuck) is only ever delivered by WEBHOOK.');
            $this->line('  So the lookup path is verified with one tiny real purchase on live keys; the webhook path is verified with: php artisan vtu:sandbox-e2e');

            foreach ($orders as $label => $o) {
                $this->line(sprintf('requery %-9s → n/a in the sandbox (not persisted)', $label));
            }

            return $ok;
        }

        $this->newLine();
        $this->line('Results:');

        foreach ($orders as $label => $o) {
            if ($o['first']->reference === null) {
                $this->line(sprintf('requery %-9s → skipped: the purchase was not accepted, so there is nothing to look up', $label));
                $ok = false;
                continue;
            }

            if ($o['expected'] === VendorOutcome::PENDING) {
                $this->pace();
                $o['final'] = $gateway->requery($o['p']);
                $o['trail'][] = sprintf('+%ds %s', $this->elapsed(), $gateway->lastExchange['status'] ?? 'HTTP ' . ($gateway->lastExchange['http'] ?? '?'));
            }

            $final = $o['final'];
            $status = $final?->status ?? VendorOutcome::PENDING;
            $good = $status === $o['expected'];
            $this->line(sprintf('requery %-9s → %-7s %s', $label, $status, $good ? '✓' : "✗ expected {$o['expected']}"));
            $this->line('    timeline: ' . implode(' → ', $o['trail']));

            if (! $good) {
                $this->line('    last reply: ' . $this->describe($gateway->lastExchange));
                if ($o['expected'] !== VendorOutcome::PENDING) {
                    $this->line("    → Still not final after {$timeout}s. If the timeline shows the vendor status changing (e.g. processing → completed) the adapter is fine and the sandbox is just slow: re-run with --timeout=300. If it shows an unexpected status word, send me this output.");
                }
            }

            $ok = $ok && $good;
        }

        return $ok;
    }

    /** @param array<string,mixed> $x */
    private function isNotPersisted(array $x): bool
    {
        return ($x['http'] ?? null) === 404 && stripos((string) ($x['error_message'] ?? ''), 'not persisted') !== false;
    }

    /** @param array<string,mixed> $x */
    private function describe(array $x): string
    {
        if (! empty($x['exception'])) {
            return 'no answer: ' . $x['exception'];
        }

        $parts = ['HTTP ' . ($x['http'] ?? '?')];
        if (! empty($x['error_code'])) {
            $parts[] = $x['error_code'];
        }
        if (! empty($x['error_message'])) {
            $parts[] = '"' . $x['error_message'] . '"';
        }
        if (! empty($x['status'])) {
            $parts[] = 'status=' . $x['status'];
        }

        return implode(' · ', $parts);
    }

    /** @param array<string,mixed> $x @return array<int,string> */
    private function hints(array $x): array
    {
        return match ($x['error_code'] ?? null) {
            'validation_failed'     => ['The vendor rejected the request body. Read its message above (a phone prefix that does not match the network is the usual cause).'],
            'invalid_scope'         => ['This key is missing a scope. It needs bills:read, bills:write and transactions:read.'],
            'authentication_failed' => ['The key was not accepted. Check VTU_API_KEY is the full vtu_sk_test_ secret key.'],
            'environment_mismatch'  => ['A live key is being used on the sandbox host (or the reverse).'],
            'insufficient_funds'    => ['The (sandbox) wallet balance is too low for this purchase.'],
            'idempotency_key_required' => ['The vendor says no Idempotency-Key arrived. That would be a bug in the adapter: send me this output.'],
            'rate_limit_exceeded', 'polling_too_frequent' => ['Sandbox keys allow 10 requests per minute. Wait a minute and run the check again.'],
            default => [],
        };
    }
}
