<?php

namespace App\Console\Commands;

use App\Models\Purchase;
use App\Services\VtuNgV1Client;
use App\Services\VtuNgV1Gateway;
use App\Support\VendorOutcome;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class VtuSandboxCheck extends Command
{
    protected $signature = 'vtu:sandbox-check {--wait=5 : Seconds to wait for the sandbox to finish its simulated orders}';

    protected $description = 'Exercise the vtu.ng v1 integration against the SANDBOX and report whether it behaves as the adapter expects';

    public function handle(VtuNgV1Client $client, VtuNgV1Gateway $gateway): int
    {
        // Hard stop: this command buys things. It must never touch the live API.
        if (! $client->isSandbox()) {
            $this->error('Refusing to run: VTU_BASE_URL is not the sandbox host.');
            $this->line('Set VTU_BASE_URL=https://sandbox.vtu.ng/v1 and a vtu_sk_test_ key in VTU_API_KEY, then retry.');

            return self::FAILURE;
        }

        $this->info('Sandbox keys allow 10 requests/minute; this check uses about 9 and paces itself.');
        $ok = true;

        // 1–2. Read endpoints.
        $catalog = $client->request('GET', '/bills/catalog');
        $this->line(sprintf('catalog ............ HTTP %d, %d bill types', $catalog['status'], is_array($catalog['body']['data'] ?? null) ? count($catalog['body']['data']) : 0));
        $ok = $ok && $catalog['status'] === 200;

        $plans = $client->request('GET', '/bills/data-plans', ['network' => 'mtn']);
        $first = $plans['body']['data'][0] ?? ($plans['body']['data']['plans'][0] ?? null);
        $this->line(sprintf('data-plans (mtn) ... HTTP %d, first plan: %s', $plans['status'], $first ? json_encode($first) : 'n/a'));
        $ok = $ok && $plans['status'] === 200;

        // 3–5. Purchases. The LAST 4 DIGITS of the phone choose the outcome, and airtime numbers are
        // checked against the network's prefixes, so these use a real MTN prefix (0803).
        $cases = [
            ['completed', '08031234567', VendorOutcome::SUCCESS],
            ['refunded',  '08031230000', VendorOutcome::FAILED],
            ['stuck',     '08031239999', VendorOutcome::PENDING],
        ];

        $orders = [];
        foreach ($cases as [$label, $phone, $expected]) {
            $p = new Purchase([
                'service' => 'airtime', 'provider' => 'mtn', 'customer_ref' => $phone, 'amount_kobo' => 10_000,
                'request_id' => 'ez_sandbox_' . Str::lower(Str::random(12)), 'submitted_at' => now(),
            ]);
            $outcome = $gateway->purchase($p);
            $p->vendor_reference = $outcome->reference;
            $orders[$label] = [$p, $outcome, $expected];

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

        // 6–8. Final states (only for orders the vendor actually accepted).
        $this->line('waiting ' . max(0, (int) $this->option('wait')) . 's for the sandbox to finish…');
        sleep(max(0, (int) $this->option('wait')));

        foreach ($orders as $label => [$p, $first, $expected]) {
            if ($first->reference === null) {
                $this->line(sprintf('requery %-9s → skipped: the purchase was not accepted, so there is nothing to look up', $label));
                continue;
            }

            $final = $gateway->requery($p);
            $good = $final->status === $expected;
            $this->line(sprintf('requery %-9s → %-7s %s', $label, $final->status, $good ? '✓' : "✗ expected {$expected}"));
            $ok = $ok && $good;
        }

        // 9. Idempotency: the same order again must return the SAME transaction.
        [$p, $first] = $orders['completed'];
        if ($first->reference === null) {
            $this->line('idempotent replay ... skipped: the first purchase was not accepted');
            $ok = false;
        } else {
            $replay = $gateway->purchase($p);
            $same = $replay->reference !== null && $replay->reference === $first->reference;
            $this->line(sprintf('idempotent replay ... %s', $same ? '✓ same transaction returned' : '✗ a different transaction was created'));
            $ok = $ok && $same;
        }

        $this->newLine();
        $ok
            ? $this->info('All checks passed: the adapter matches the sandbox.')
            : $this->error('Some checks failed. Do not go live. Send me this output.');

        return $ok ? self::SUCCESS : self::FAILURE;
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
