<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Feature;

use Illuminate\Http\Request;
use Moffhub\Billing\Models\Payment;
use Moffhub\Billing\Tests\BaseTestCase;

class PaymentGeoTest extends BaseTestCase
{
    public function test_metadata_supplies_the_point_accuracy_and_device(): void
    {
        $payment = Payment::factory()->create(['metadata' => ['latitude' => -2.2717, 'longitude' => 40.902, 'accuracy_meters' => 12.5, 'device_serial' => 'POS-0001']])->refresh();

        $this->assertEquals(-2.2717, $payment->lat);
        $this->assertEquals(40.902, $payment->lng);
        $this->assertEquals(12.5, $payment->accuracy_m);
        $this->assertSame('POS-0001', $payment->device_id);
    }

    public function test_the_request_supplies_it_when_metadata_does_not(): void
    {
        app(Request::class)->merge(['latitude' => '-1.2921', 'longitude' => '36.8219', 'accuracy' => '8']);
        app(Request::class)->headers->set('X-Device-Id', 'MOBILE-7');

        $payment = Payment::factory()->create()->refresh();

        $this->assertEquals(-1.2921, $payment->lat);
        $this->assertEquals(8, $payment->accuracy_m);
        $this->assertSame('MOBILE-7', $payment->device_id);
    }

    public function test_bad_or_half_points_are_dropped_and_gateway_payments_carry_none(): void
    {
        foreach ([['latitude' => 120, 'longitude' => 40], ['latitude' => 1.0], []] as $metadata) {
            $payment = Payment::factory()->create(['metadata' => $metadata === [] ? null : $metadata])->refresh();
            $this->assertNull($payment->lat);
            $this->assertNull($payment->lng);
            $this->assertNull($payment->accuracy_m);
        }
    }

    public function test_capture_can_be_switched_off(): void
    {
        config()->set('billing.geo.capture', false);

        $payment = Payment::factory()->create(['metadata' => ['latitude' => 1.0, 'longitude' => 2.0]])->refresh();

        $this->assertNull($payment->lat);
    }
}
