<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ImportLegacyProducts extends Command
{
    protected $signature = 'products:import-legacy
        {--price-field=sale : Which legacy price to CHARGE: "sale" (sale_price, falling back to price) or "list" (price)}
        {--dry-run : Show what would be imported without writing anything}';

    protected $description = 'Import the data and TV plans from the legacy data_variations / tv_variations tables into products';

    public function handle(): int
    {
        $field = $this->option('price-field');
        if (! in_array($field, ['sale', 'list'], true)) {
            $this->error('--price-field must be "sale" or "list".');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $this->line($dry ? 'DRY RUN: nothing will be written.' : 'Importing…');

        foreach (['data' => 'data_variations', 'tv' => 'tv_variations'] as $service => $table) {
            if (! Schema::hasTable($table)) {
                $this->warn("Table {$table} not found, skipping {$service}.");
                continue;
            }

            $imported = 0;
            $skipped = [];

            foreach (DB::table($table)->get() as $row) {
                $mapped = $service === 'data' ? $this->mapData($row, $field) : $this->mapTv($row);

                if (is_string($mapped)) {
                    $skipped[] = $mapped;
                    continue;
                }

                if (! $dry) {
                    // Legacy ids belong to the vtu.ng v2 API only.
                    Product::updateOrCreate(
                        ['source' => 'v2', 'service' => $service, 'provider' => $mapped['provider'], 'vendor_code' => $mapped['vendor_code']],
                        $mapped,
                    );
                }
                $imported++;
            }

            $this->info("{$service}: {$imported} " . ($dry ? 'would be imported' : 'imported') . ', ' . count($skipped) . ' skipped');
            foreach (array_slice($skipped, 0, 10) as $reason) {
                $this->line("  - {$reason}");
            }
        }

        $this->newLine();
        $this->comment('Check the prices before going live: the amount charged to customers comes from this table.');

        return self::SUCCESS;
    }

    /** @return array<string,mixed>|string a product row, or the reason the row was skipped */
    private function mapData(object $r, string $field): array|string
    {
        $list = $this->kobo($r->price ?? null);
        $sale = $this->kobo($r->sale_price ?? null);
        $charged = $field === 'sale' ? ($sale ?? $list) : ($list ?? $sale);

        if (! $charged || $charged <= 0 || empty($r->service_id) || ! isset($r->variation_id)) {
            return "data variation #" . ($r->variation_id ?? '?') . ': missing provider or a usable price';
        }

        return [
            'provider'        => strtolower(trim($r->service_id)),
            'vendor_code'     => (string) $r->variation_id,
            'name'            => (string) ($r->bundle_name ?? 'Data plan'),
            'category'        => isset($r->category) ? strtolower($r->category) : null,
            'validity'        => $r->validity ?? null,
            'price_kobo'      => $charged,
            'list_price_kobo' => ($list && $list !== $charged) ? $list : null,
            'active'          => true,
        ];
    }

    private function mapTv(object $r): array|string
    {
        $price = $this->kobo($r->price ?? null);

        if (! $price || $price <= 0 || empty($r->service_id) || ! isset($r->variation_id)) {
            return "tv variation #" . ($r->variation_id ?? '?') . ': missing provider or a usable price';
        }

        return [
            'provider'        => strtolower(trim($r->service_id)),
            'vendor_code'     => (string) $r->variation_id,
            'name'            => (string) ($r->package_name ?? 'TV package'),
            'category'        => null,
            'validity'        => null,
            'price_kobo'      => $price,
            'list_price_kobo' => null,
            // Anything the legacy table marks as unavailable stays inactive.
            'active'          => ! preg_match('/un-?avail|not|out|^no$|^0$|false/i', (string) ($r->availability ?? 'yes')),
        ];
    }

    private function kobo(mixed $value): ?int
    {
        $clean = preg_replace('/[^0-9.]/', '', (string) $value);

        if ($clean === '' || $clean === null) {
            return null;
        }

        try {
            return Money::toKobo($clean);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
