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

        // 3–5. Purchases. The last 4 digits of the phone choose the outcome.
        $cases = [
            ['completed', '08012345678', VendorOutcome::SUCCESS],
            ['refunded',  '08012340000', VendorOutcome::FAILED],
            ['stuck',     '08012349999', VendorOutcome::PENDING],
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
            $ok = $ok && $good;
        }

        // 6–8. Final states.
        $wait = max(0, (int) $this->option('wait'));
        $this->line("waiting {$wait}s for the sandbox to finish…");
        sleep($wait);

        foreach ($orders as $label => [$p, , $expected]) {
            $final = $gateway->requery($p);
            $good = $final->status === $expected;
            $this->line(sprintf('requery %-9s → %-7s %s', $label, $final->status, $good ? '✓' : "✗ expected {$expected}"));
            $ok = $ok && $good;
        }

        // 9. Idempotency: the same order again must return the SAME transaction.
        [$p, $first] = $orders['completed'];
        $replay = $gateway->purchase($p);
        $same = $replay->reference !== null && $replay->reference === $first->reference;
        $this->line(sprintf('idempotent replay ... %s', $same ? '✓ same transaction returned' : '✗ a different transaction was created'));
        $ok = $ok && $same;

        $this->newLine();
        $ok
            ? $this->info('All checks passed: the adapter matches the sandbox.')
            : $this->error('Some checks failed. Do not go live. Send me this output.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
