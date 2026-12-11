<?php

namespace Tests\Unit;

use App\Services\PriceFloor;
use Tests\TestCase;

class PriceFloorTest extends TestCase
{
    private PriceFloor $floor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->floor = new PriceFloor;
    }

    public function test_small_cost_covers_five_percent_after_the_payment_fee(): void
    {
        $cost = 4.0;
        $price = $this->floor->minimum($cost);

        $this->assertSame(6.08, $price);
        $this->assertGreaterThanOrEqual(
            $cost * 1.15 / 0.95,
            $price * (1 - 0.039) - 1
        );
    }

    public function test_cost_above_the_shipping_threshold_includes_the_allowance(): void
    {
        $cost = 5000.0;
        $price = $this->floor->minimum($cost);
        $base = $cost * 1.15 / 0.95;
        $net = $price * (1 - 0.039) - 1 - 201;

        $this->assertGreaterThan(1500, $price);
        $this->assertGreaterThanOrEqual($base - 0.02, $net);
        $this->assertSame(6508.47, $price);
    }

    public function test_unknown_or_zero_cost_has_no_floor(): void
    {
        $this->assertNull($this->floor->minimum(null));
        $this->assertNull($this->floor->minimum(0));
        $this->assertNull($this->floor->minimum(-5));
    }

    public function test_clamp_raises_and_does_not_lower_without_a_cost(): void
    {
        $raised = $this->floor->clamp(50, 100, 50, 'SKU-1', 'test');
        $this->assertTrue($raised['clamped']);
        $this->assertSame($this->floor->minimum(100), $raised['price']);

        $kept = $this->floor->clamp(40, null, 80, 'SKU-2', 'test');
        $this->assertTrue($kept['flagged']);
        $this->assertSame(80.0, $kept['price']);

        $allowed = $this->floor->clamp(90, null, 80, 'SKU-3', 'test');
        $this->assertFalse($allowed['flagged']);
        $this->assertSame(90.0, $allowed['price']);
    }

    public function test_rejection_names_the_minimum_and_not_the_cost(): void
    {
        $message = $this->floor->rejection(10, 100, 500, 'SKU', 'admin');

        $this->assertNotNull($message);
        $this->assertStringContainsString('R'.$this->floor->minimum(100), $message);
        $this->assertStringNotContainsString('100', $message);
    }

    public function test_ex_vat_cost_ignores_a_back_calculated_cost_without_a_supplier(): void
    {
        $curated = (object) ['cost_price' => 1673, 'supplier_cost_price' => null, 'supplier_name' => null, 'import_source' => null];
        $this->assertNull($this->floor->exVatCost($curated));

        $syntech = (object) ['cost_price' => 800, 'supplier_cost_price' => null, 'supplier_name' => 'Syntech', 'import_source' => null];
        $this->assertSame(800.0, $this->floor->exVatCost($syntech));

        $explicit = (object) ['cost_price' => 10, 'supplier_cost_price' => 640, 'supplier_name' => null, 'import_source' => null];
        $this->assertSame(640.0, $this->floor->exVatCost($explicit));
    }

    public function test_known_monitor_listing_is_an_outlier(): void
    {
        $product = (object) ['sku' => '210-BMDW', 'model_number' => 'P2722HE', 'name' => 'Dell 27" monitor'];
        $floor = $this->floor->minimum(4000);

        $this->assertSame('manual_review', $this->floor->outlierReason($product, 20850, $floor));
    }
}
