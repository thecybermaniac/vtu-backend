<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\VtuNgV1Client;
use App\Support\Money;
use Illuminate\Console\Command;

class SyncVtuProducts extends Command
{
    protected $signature = 'products:sync-vtu
        {--markup=0 : Percent added on top of the vendor price for NEW products (e.g. 5 for +5%)}
        {--update-prices : Also reset the selling price of EXISTING products from the vendor price + markup}
        {--allow-sandbox : Allow syncing from the sandbox host (sandbox plans use sbx_ codes; never do this on production)}
        {--dry-run : Show what would change without writing anything}';

    protected $description = 'Build the data/TV product catalog from the vtu.ng v1 plan lists';

    /** [service, our provider name, endpoint, query] */
    private const TARGETS = [
        ['data', 'mtn',     '/bills/data-plans',     ['network' => 'mtn']],
        ['data', 'glo',     '/bills/data-plans',     ['network' => 'glo']],
        ['data', 'airtel',  '/bills/data-plans',     ['network' => 'airtel']],
        ['data', '9mobile', '/bills/data-plans',     ['network' => 't2mobile']],
        ['tv',   'dstv',      '/bills/cable-packages', ['provider' => 'dstv']],
        ['tv',   'gotv',      '/bills/cable-packages', ['provider' => 'gotv']],
        ['tv',   'startimes', '/bills/cable-packages', ['provider' => 'startimes']],
    ];

    public function handle(VtuNgV1Client $client): int
    {
        if ($client->isSandbox() && ! $this->option('allow-sandbox')) {
            $this->error('VTU_BASE_URL is the SANDBOX host. Its plans use sbx_ codes that do not work in production.');
            $this->line('Use --allow-sandbox only on a development or staging database.');

            return self::FAILURE;
        }

        $markup = (float) $this->option('markup');
        $dry = (bool) $this->option('dry-run');
        $this->line($dry ? 'DRY RUN: nothing will be written.' : 'Syncing…');

        $problems = 0;

        foreach (self::TARGETS as [$service, $provider, $path, $query]) {
            try {
                $res = $client->request('GET', $path, $query);
            } catch (\Throwable $e) {
                $this->warn("{$service}/{$provider}: could not reach vtu.ng ({$e->getMessage()}); left unchanged");
                $problems++;
                continue;
            }

            $plans = $res['status'] === 200 ? $this->plans($res['body']) : [];

            // Never deactivate anything because of a failed or empty answer.
            if ($plans === []) {
                $this->warn("{$service}/{$provider}: no plans in the response (HTTP {$res['status']}); left unchanged");
                $problems++;
                continue;
            }

            [$created, $updated, $deactivated, $belowCost] = $this->apply($service, $provider, $plans, $markup, (bool) $this->option('update-prices'), $dry);

            $this->info(sprintf('%s/%s: %d plans (%d new, %d updated, %d no longer offered)', $service, $provider, count($plans), $created, $updated, $deactivated));
            foreach ($belowCost as $line) {
                $this->warn("  below cost, deactivated: {$line}");
            }
        }

        $this->newLine();
        $this->comment('New products are priced at the vendor price + markup. Existing selling prices are left alone unless --update-prices is given.');

        return $problems > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0:int,1:int,2:int,3:array<int,string>} */
    private function apply(string $service, string $provider, array $plans, float $markup, bool $updatePrices, bool $dry): array
    {
        $created = $updated = 0;
        $belowCost = [];
        $seen = [];

        foreach ($plans as $plan) {
            $code = isset($plan['variation_code']) ? (string) $plan['variation_code'] : '';
            $cost = $this->kobo($plan['amount'] ?? null);
            $name = (string) ($plan['name'] ?? '');

            if ($code === '' || $name === '' || ! $cost || $cost <= 0) {
                continue;
            }

            $seen[] = $code;
            $sellAt = (int) round($cost * (1 + $markup / 100));
            $existing = Product::query()->where(['source' => 'v1', 'service' => $service, 'provider' => $provider, 'vendor_code' => $code])->first();

            if (! $existing) {
                $created++;
                if (! $dry) {
                    Product::create([
                        'source' => 'v1', 'service' => $service, 'provider' => $provider, 'vendor_code' => $code,
                        'name' => $name, 'category' => $this->category($name), 'validity' => $this->validity($name),
                        'price_kobo' => $sellAt, 'cost_kobo' => $cost, 'active' => true,
                    ]);
                }
                continue;
            }

            $price = $updatePrices ? $sellAt : (int) $existing->price_kobo;
            $active = true;

            if ($price < $cost) {
                $active = false; // would lose money on every sale
                $belowCost[] = "{$name} (sells {$price}, costs {$cost})";
            }

            $updated++;
            if (! $dry) {
                $existing->update([
                    'name' => $name, 'category' => $this->category($name), 'validity' => $this->validity($name),
                    'price_kobo' => $price, 'cost_kobo' => $cost, 'active' => $active,
                ]);
            }
        }

        // A plan the vendor stopped listing can no longer be sold.
        $gone = Product::query()
            ->where(['source' => 'v1', 'service' => $service, 'provider' => $provider, 'active' => true])
            ->whereNotIn('vendor_code', $seen);
        $deactivated = (clone $gone)->count();
        if (! $dry) {
            $gone->update(['active' => false]);
        }

        return [$created, $updated, $deactivated, $belowCost];
    }

    /** The plan list's position in the response is not fixed in the public docs, so look in the likely places. */
    private function plans(?array $body): array
    {
        if ($body === null) {
            return [];
        }

        foreach ([$body['data']['plans'] ?? null, $body['data']['packages'] ?? null, $body['data'] ?? null, $body['plans'] ?? null, $body['packages'] ?? null, $body] as $candidate) {
            if (is_array($candidate) && array_is_list($candidate) && $candidate !== [] && is_array($candidate[0])) {
                return $candidate;
            }
        }

        return [];
    }

    private function kobo(mixed $amount): ?int
    {
        if (is_array($amount)) {
            $amount = $amount['raw'] ?? null;
        }

        $clean = preg_replace('/[^0-9.]/', '', (string) $amount);

        try {
            return $clean === '' ? null : Money::toKobo($clean);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function category(string $name): ?string
    {
        $n = strtolower($name);

        return match (true) {
            (bool) preg_match('/\bdaily\b|\b1 ?day\b|24 ?h/', $n)     => 'daily',
            (bool) preg_match('/\bweekly\b|\b7 ?days?\b/', $n)        => 'weekly',
            (bool) preg_match('/\bmonthly\b|\b30 ?days?\b|\b1 ?month\b/', $n) => 'monthly',
            default => null,
        };
    }

    private function validity(string $name): ?string
    {
        return preg_match('/(\d+)\s*(day|days|week|weeks|month|months)\b/i', $name, $m)
            ? $m[1] . ' ' . strtolower($m[2])
            : null;
    }
}
