<?php

namespace App\Services\Manufacturing;

use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Model;

/**
 * Batch and serial details of the stock movements production makes: a tracked
 * component can be issued and returned, and a tracked product can be received,
 * without the operator typing what the system can work out.
 */
final class Tracking
{
    /**
     * A serial-tracked component: the serials named, or else the oldest ones in the warehouse.
     *
     * @return array{serials?: array<int, string>}
     */
    public static function issue(Product $product, int $warehouseId, float $quantity, array $serials = []): array
    {
        if ($product->tracking !== 'serial') {
            return [];
        }
        $serials = self::clean($serials);
        if (! $serials) {
            $serials = ProductSerial::where('product_id', $product->id)->where('warehouse_id', $warehouseId)->where('status', 'in_stock')
                ->orderBy('id')->limit((int) round($quantity))->pluck('serial_number')->all();
        }

        return ['serials' => $serials];
    }

    /**
     * What came out of a document goes back to the batch it left (a serial's own record remembers its document).
     *
     * @return array{batch_id?: int}
     */
    public static function returned(Product $product, Model $source, string $outType): array
    {
        if ($product->tracking !== 'batch') {
            return [];
        }
        $batchId = StockMovement::where('product_id', $product->id)->where('source_type', $source->getMorphClass())->where('source_id', $source->getKey())
            ->where('type', $outType)->whereNotNull('batch_id')->orderByDesc('id')->value('batch_id');

        return $batchId ? ['batch_id' => (int) $batchId] : [];
    }

    /**
     * A tracked product coming out of production: the batch named or one named after the document;
     * the serials named or a run numbered after the document.
     *
     * @return array{batch_number?: string, serials?: array<int, string>}
     */
    public static function output(Product $product, string $reference, float $quantity, ?string $batch = null, array $serials = []): array
    {
        if ($product->tracking === 'batch') {
            return ['batch_number' => trim((string) $batch) !== '' ? trim((string) $batch) : $reference];
        }
        if ($product->tracking !== 'serial') {
            return [];
        }
        $serials = self::clean($serials);
        if (! $serials) {
            $from = ProductSerial::where('product_id', $product->id)->where('serial_number', 'like', $reference.'-%')->count();
            for ($i = 1; $i <= (int) round($quantity); $i++) {
                $serials[] = $reference.'-'.str_pad((string) ($from + $i), 4, '0', STR_PAD_LEFT);
            }
        }

        return ['serials' => $serials];
    }

    /** @return array<int, string> */
    public static function clean(array|string|null $serials): array
    {
        $serials = is_array($serials) ? $serials : preg_split('/[\s,،;]+/u', (string) $serials);

        return array_values(array_unique(array_filter(array_map(fn ($s) => trim((string) $s), $serials ?: []), fn ($s) => $s !== '')));
    }
}
