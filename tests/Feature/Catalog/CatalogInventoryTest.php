<?php

namespace Tests\Feature\Catalog;

use App\Authorization\RoleName;
use App\Catalog\Quantity;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Inventory\BatchStock;
use App\Services\Inventory\InventoryLedger;
use App\Services\Inventory\SerialStock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PDOException;
use Tests\TestCase;

class CatalogInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_concurrent_balance_insert_is_recovered_without_changing_quantity_rules(): void
    {
        $manager = $this->userWithRole(RoleName::WarehouseManager);
        $product = $this->makeProduct('هاتف', 'PHONE-1', null, $this->piece());
        $warehouse = Warehouse::query()->create(['name' => 'الرئيسي', 'code' => 'MAIN', 'is_active' => true]);

        $ledger = new class(app(BatchStock::class), app(SerialStock::class)) extends InventoryLedger
        {
            public bool $rejectedInsert = false;

            public function __construct(BatchStock $stock, SerialStock $serials)
            {
                parent::__construct($stock, $serials);
            }

            protected function insertBalance(Product $product, Warehouse $warehouse): void
            {
                if ($this->rejectedInsert) {
                    parent::insertBalance($product, $warehouse);

                    return;
                }

                $this->rejectedInsert = true;
                InventoryBalance::query()->create([
                    'product_id' => $product->id,
                    'warehouse_id' => $warehouse->id,
                    'quantity' => '0.0000',
                ]);

                throw new UniqueConstraintViolationException(
                    'sqlite',
                    'insert into inventory_balances',
                    [],
                    new PDOException('UNIQUE constraint failed: inventory_balances.product_id, inventory_balances.warehouse_id'),
                );
            }
        };

        $ledger->opening($manager, $product, $warehouse, '4', null);

        $this->assertTrue($ledger->rejectedInsert);
        $this->assertSame(1, InventoryBalance::query()->count());
        $this->assertSame('4.0000', InventoryBalance::query()->value('quantity'));
        $this->assertSame('4.0000', $this->ledgerQuantity($product->id, $warehouse->id));

        try {
            $ledger->adjust($manager, $product, $warehouse, 'out', '5', 'أكثر من الرصيد');
            $this->fail('Negative stock was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }

        $this->assertSame('4.0000', InventoryBalance::query()->value('quantity'));
    }

    public function test_opening_stock_is_rejected_after_an_adjustment_and_allowed_on_a_fresh_identity(): void
    {
        $manager = $this->userWithRole(RoleName::WarehouseManager);
        $product = $this->makeProduct('هاتف', 'PHONE-OPEN', null, $this->piece());
        $warehouse = Warehouse::query()->create(['name' => 'الرئيسي', 'code' => 'OPEN-1', 'is_active' => true]);
        $other = Warehouse::query()->create(['name' => 'الفرع', 'code' => 'OPEN-2', 'is_active' => true]);
        $ledger = app(InventoryLedger::class);

        $ledger->adjust($manager, $product, $warehouse, InventoryMovement::DIRECTION_IN, '3.0000', 'تسوية قبل الافتتاح');

        try {
            $ledger->opening($manager, $product, $warehouse, '1', null);
            $this->fail('Opening stock was accepted after an adjustment.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('type', $exception->errors());
        }

        $this->assertSame('3.0000', InventoryBalance::query()->where('warehouse_id', $warehouse->id)->value('quantity'));
        $this->assertSame(1, InventoryMovement::query()->where('warehouse_id', $warehouse->id)->count());

        $ledger->opening($manager, $product, $other, '2', 'افتتاح');

        $this->assertSame('2.0000', InventoryBalance::query()->where('warehouse_id', $other->id)->value('quantity'));
        $this->assertSame('3.0000', InventoryBalance::query()->where('warehouse_id', $warehouse->id)->value('quantity'));
    }

    private function piece(): Unit
    {
        return Unit::query()->create([
            'name' => 'حبة',
            'code' => 'PCS',
            'operator' => '*',
            'factor' => '1.0000',
            'is_active' => true,
        ]);
    }

    private function makeProduct(string $name, string $sku, ?string $barcode, Unit $unit, ?string $stockAlert = null): Product
    {
        return Product::query()->create([
            'type' => 'standard',
            'name' => $name,
            'sku' => $sku,
            'barcode' => $barcode,
            'unit_id' => $unit->id,
            'cost' => '10.0000',
            'selling_price' => '20.0000',
            'minimum_price' => '15.0000',
            'stock_alert' => $stockAlert,
            'is_active' => true,
        ]);
    }

    private function ledgerQuantity(int $productId, int $warehouseId): string
    {
        $quantity = '0.0000';

        InventoryMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->orderBy('id')
            ->get()
            ->each(function (InventoryMovement $movement) use (&$quantity): void {
                $quantity = $movement->direction === InventoryMovement::DIRECTION_IN
                    ? Quantity::add($quantity, (string) $movement->quantity)
                    : Quantity::subtract($quantity, (string) $movement->quantity);
            });

        return $quantity;
    }
}
