<?php

namespace App\Console\Commands;

use App\Models\Inventory;
use App\Models\Product;
use App\Services\Audit\AuditLogger;
use App\Support\Sales\ProductUnitPricingForBranch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Corrige fichas de inventario que quedaron con costo y precios en 0 (las creaba un traslado al
 * llegar un producto por primera vez a una sucursal). Les pone el costo del producto (o, si no tiene,
 * el mayor costo de ese producto en otra sucursal) y el modelo recalcula IVA y precios con el margen
 * de esa sucursal. No toca cantidades, fichas con precio especial ni fichas que ya tienen costo.
 * Sin --apply solo muestra lo que haría.
 */
class FillZeroCostInventoryRowsCommand extends Command
{
    protected $signature = 'inventory:fill-zero-cost-rows
        {--branch= : ID de la sucursal (sin esto, todas)}
        {--apply : Guardar los cambios}';

    protected $description = 'Pone costo y precios a las fichas de inventario que quedaron en 0 (simulación por defecto)';

    public function handle(): int
    {
        $branchId = $this->option('branch') !== null ? (int) $this->option('branch') : null;
        $apply = (bool) $this->option('apply');

        $rows = self::zeroCostRows($branchId);

        if ($rows->isEmpty()) {
            $this->info('No hay fichas con costo y precios en 0'.($branchId ? ' en la sucursal '.$branchId : '').'.');

            return self::SUCCESS;
        }

        $products = Product::query()->whereKey($rows->pluck('product_id')->unique()->all())->get()->keyBy('id');
        $plan = [];
        $skipped = [];

        foreach ($rows as $inventory) {
            $product = $products->get($inventory->product_id);
            $cost = $product instanceof Product ? self::costFor($product) : null;

            if ($cost === null) {
                $skipped[] = [$inventory->branch_id, $inventory->product_id, $product?->name ?? 'Producto #'.$inventory->product_id];

                continue;
            }

            // Lo que cobraría la caja con la ficha corregida (un precio directo del producto sigue mandando).
            $preview = (clone $inventory)->forceFill(Inventory::financialSnapshotFromCostAndProduct($cost, $product, (int) $inventory->branch_id));
            $plan[] = [
                'inventory' => $inventory,
                'product' => $product,
                'cost' => $cost,
                'today' => ProductUnitPricingForBranch::resolve($product, (int) $inventory->branch_id, $inventory)['unit_net'],
                'new' => ProductUnitPricingForBranch::resolve($product, (int) $inventory->branch_id, $preview)['unit_net'],
            ];
        }

        $this->table(
            ['Sucursal', 'Producto', 'Costo', 'Precio que cobra hoy', 'Precio que cobrará'],
            array_map(fn (array $row): array => [
                $row['inventory']->branch_id,
                mb_substr((string) $row['product']->name, 0, 45),
                number_format($row['cost'], 2, ',', '.'),
                number_format($row['today'], 2, ',', '.'),
                number_format($row['new'], 2, ',', '.'),
            ], $plan),
        );

        $changes = count(array_filter($plan, fn (array $row): bool => abs($row['today'] - $row['new']) >= 0.01));
        $atZero = count(array_filter($plan, fn (array $row): bool => $row['today'] <= 0.0));

        if ($skipped !== []) {
            $this->warn('Sin costo en ningún lado (se dejan igual, '.count($skipped).'):');

            foreach ($skipped as [$branch, $productId, $name]) {
                $this->line('  Sucursal '.$branch.' · #'.$productId.' '.$name);
            }
        }

        $this->info('Resumen: '.count($plan).' fichas a corregir · '.$changes.' cambian el precio que cobra la caja hoy ('.$atZero.' hoy se cobran en 0) · '.count($skipped).' sin costo.');

        if (! $apply) {
            $this->info('Simulación: no se guardó nada. Para aplicar, repita con --apply.');

            return self::SUCCESS;
        }

        if (! $this->confirm('¿Poner costo y precios a '.count($plan).' fichas de inventario?')) {
            $this->warn('Cancelado: no se guardó nada.');

            return self::FAILURE;
        }

        $saved = 0;

        DB::transaction(function () use ($plan, &$saved): void {
            foreach ($plan as $row) {
                /** @var Inventory $inventory */
                $inventory = Inventory::query()->whereKey($row['inventory']->getKey())->lockForUpdate()->first();

                if (! $inventory instanceof Inventory || (float) ($inventory->cost_price ?? 0) > 0.0 || $inventory->branchSpecialPriceAmount() !== null) {
                    continue;
                }

                $inventory->cost_price = round($row['cost'], 8);
                $inventory->updated_by = 'sistema (inventory:fill-zero-cost-rows)';
                $inventory->save();
                $saved++;
            }
        });

        AuditLogger::record(
            event: 'inventory_zero_cost_rows_filled',
            description: 'Inventario: se pusieron costo y precios a fichas que habían quedado en 0 tras un traslado.',
            properties: [
                'branch_id' => $branchId,
                'rows_saved' => $saved,
                'rows_skipped_without_cost' => count($skipped),
                'cashier_price_changes' => $changes,
            ],
        );

        $this->info('Listo: '.$saved.' fichas corregidas.');

        return self::SUCCESS;
    }

    /**
     * Fichas con costo y precios en 0 y sin precio especial.
     *
     * @return \Illuminate\Support\Collection<int, Inventory>
     */
    public static function zeroCostRows(?int $branchId): \Illuminate\Support\Collection
    {
        return Inventory::query()
            ->when($branchId !== null && $branchId > 0, fn ($query) => $query->where('branch_id', $branchId))
            ->where(fn ($query) => $query->whereNull('cost_price')->orWhere('cost_price', '<=', 0))
            ->where(fn ($query) => $query->whereNull('final_price_without_vat')->orWhere('final_price_without_vat', '<=', 0))
            ->where(fn ($query) => $query->whereNull('final_price_with_vat')->orWhere('final_price_with_vat', '<=', 0))
            ->where(fn ($query) => $query->whereNull('branch_special_price')->orWhere('branch_special_price', ''))
            ->orderBy('branch_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * Costo del producto; si no tiene, el mayor costo de ese producto en otra sucursal. Null si no hay.
     */
    public static function costFor(Product $product): ?float
    {
        $cost = (float) ($product->cost_price ?? 0);

        if ($cost > 0.0) {
            return $cost;
        }

        $branchCost = (float) Inventory::query()->where('product_id', $product->getKey())->max('cost_price');

        return $branchCost > 0.0 ? $branchCost : null;
    }
}
