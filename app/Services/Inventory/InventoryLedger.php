<?php

namespace App\Services\Inventory;

use App\Catalog\ProductType;
use App\Catalog\Quantity;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryLedger
{
    public function __construct(private BatchStock $batches, private SerialStock $serials) {}

    /**
     * @param  list<array<string, mixed>>  $batches
     */
    public function opening(
        User $actor,
        Product $product,
        Warehouse $warehouse,
        string $quantity,
        ?string $note,
        array $batches = [],
        array $serials = [],
    ): InventoryMovement {
        return $this->record(
            actor: $actor,
            product: $product,
            warehouse: $warehouse,
            type: InventoryMovement::TYPE_OPENING,
            direction: InventoryMovement::DIRECTION_IN,
            quantity: $quantity,
            note: $note,
            batches: $batches,
            serials: $serials,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $batches
     */
    public function adjust(
        User $actor,
        Product $product,
        Warehouse $warehouse,
        string $direction,
        string $quantity,
        string $note,
        array $batches = [],
        array $serials = [],
    ): InventoryMovement {
        return $this->record(
            actor: $actor,
            product: $product,
            warehouse: $warehouse,
            type: InventoryMovement::TYPE_ADJUSTMENT,
            direction: $direction,
            quantity: $quantity,
            note: $note,
            batches: $batches,
            serials: $serials,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $batches
     */
    private function record(
        User $actor,
        Product $product,
        Warehouse $warehouse,
        string $type,
        string $direction,
        string $quantity,
        ?string $note,
        bool $allowInactiveProduct = false,
        bool $allowNegative = false,
        array $batches = [],
        array $serials = [],
    ): InventoryMovement {
        $this->assertEligible($product, $warehouse, $direction, $allowInactiveProduct);
        $quantity = Quantity::normalize($quantity);

        if (! Quantity::isPositive($quantity)) {
            throw ValidationException::withMessages([
                'quantity' => __('catalog.inventory.quantity_positive'),
            ]);
        }

        return DB::transaction(function () use ($actor, $product, $warehouse, $type, $direction, $quantity, $note, $allowNegative, $batches, $serials): InventoryMovement {
            $balance = $this->acquireBalance($product, $warehouse);

            if ($type === InventoryMovement::TYPE_OPENING) {
                $exists = InventoryMovement::query()
                    ->where('product_id', $product->id)
                    ->where('warehouse_id', $warehouse->id)
                    ->lockForUpdate()
                    ->exists();

                if ($exists) {
                    throw ValidationException::withMessages([
                        'type' => __('catalog.inventory.opening_exists'),
                    ]);
                }
            }

            $next = $direction === InventoryMovement::DIRECTION_OUT
                ? Quantity::subtract((string) $balance->quantity, $quantity)
                : Quantity::add((string) $balance->quantity, $quantity);

            if (! $allowNegative && Quantity::compare($next, '0') === -1) {
                throw ValidationException::withMessages([
                    'quantity' => __('catalog.inventory.negative'),
                ]);
            }

            $movement = InventoryMovement::query()->create([
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'type' => $type,
                'direction' => $direction,
                'quantity' => $quantity,
                'note' => $note,
                'created_by' => $actor->id,
            ]);

            $balance->quantity = $next;
            $balance->save();
            $this->batches->apply($actor, $product, $warehouse, $movement, $batches);
            $this->serials->apply($actor, $product, $warehouse, $movement, $serials);

            return $movement;
        }, 3);
    }

    /**
     * Lock the balance row, creating it if this is the first movement.
     * A concurrent insert hits the unique key and is retried against the winning row.
     */
    protected function acquireBalance(Product $product, Warehouse $warehouse): InventoryBalance
    {
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $balance = $this->lockBalance($product, $warehouse);

            if ($balance instanceof InventoryBalance) {
                return $balance;
            }

            try {
                $this->insertBalance($product, $warehouse);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            $balance = $this->lockBalance($product, $warehouse);

            if ($balance instanceof InventoryBalance) {
                return $balance;
            }
        }

        throw ValidationException::withMessages([
            'quantity' => __('catalog.inventory.balance_conflict'),
        ]);
    }

    protected function lockBalance(Product $product, Warehouse $warehouse): ?InventoryBalance
    {
        return InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('warehouse_id', $warehouse->id)
            ->lockForUpdate()
            ->first();
    }

    protected function insertBalance(Product $product, Warehouse $warehouse): void
    {
        InventoryBalance::query()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => '0.0000',
        ]);
    }

    private function assertEligible(Product $product, Warehouse $warehouse, string $direction, bool $allowInactiveProduct): void
    {
        $type = $product->type instanceof ProductType
            ? $product->type
            : ProductType::from((string) $product->type);

        if (! $type->tracksStock()) {
            throw ValidationException::withMessages([
                'product_id' => __('catalog.inventory.standard_only'),
            ]);
        }

        if ($product->source_product_id !== null) {
            throw ValidationException::withMessages([
                'product_id' => __('catalog.inventory.derived_not_stocked'),
            ]);
        }

        if (! $warehouse->is_active || (! $product->is_active && ! $allowInactiveProduct)) {
            throw ValidationException::withMessages([
                'product_id' => __('catalog.inventory.inactive'),
            ]);
        }

        if (! in_array($direction, [InventoryMovement::DIRECTION_IN, InventoryMovement::DIRECTION_OUT], true)) {
            throw ValidationException::withMessages([
                'direction' => __('catalog.inventory.direction_invalid'),
            ]);
        }
    }
}
