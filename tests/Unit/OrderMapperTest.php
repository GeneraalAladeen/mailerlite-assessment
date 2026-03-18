<?php

namespace Tests\Unit;

use App\Mappers\OrderMapper;
use Carbon\Carbon;
use Tests\TestCase;

class OrderMapperTest extends TestCase
{
    private OrderMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = new OrderMapper();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function sampleRaw(array $overrides = []): array
    {
        return array_merge([
            'createdAt' => 1756892447,
            'currency'  => 'ZMW',
            'items'     => [
                ['sku' => 'nesciunt-tempore-vivo', 'name' => 'Salad',  'price' => '437.79', 'quantity' => '52611'],
                ['sku' => 'aegrus-aveho-capitulus', 'name' => 'Shirt', 'price' => '270.59', 'quantity' => '906'],
            ],
            'customer' => [
                'name'  => 'Candace Cole',
                'email' => 'Randall47@example.com',
                'city'  => 'South Jaidafort',
                'phone' => '482-637-5855',
            ],
            'orderId' => 'bafcb60acc6cace1dbad7a4c1592dcbfbf7a46bd',
            'id'      => '18',
        ], $overrides);
    }

    // -------------------------------------------------------------------------
    // map() — order fields
    // -------------------------------------------------------------------------

    public function test_map_returns_order_id_from_orderId_field(): void
    {
        $result = $this->mapper->map($this->sampleRaw());

        $this->assertSame('bafcb60acc6cace1dbad7a4c1592dcbfbf7a46bd', $result['order']['order_id']);
    }

    public function test_map_returns_currency(): void
    {
        $result = $this->mapper->map($this->sampleRaw());

        $this->assertSame('ZMW', $result['order']['currency']);
    }

    public function test_map_returns_customer_fields(): void
    {
        $result = $this->mapper->map($this->sampleRaw());

        $this->assertSame('Candace Cole',          $result['order']['customer_name']);
        $this->assertSame('Randall47@example.com', $result['order']['customer_email']);
        $this->assertSame('South Jaidafort',       $result['order']['customer_city']);
        $this->assertSame('482-637-5855',          $result['order']['customer_phone']);
    }

    public function test_map_parses_unix_timestamp_to_datetime_string(): void
    {
        $result   = $this->mapper->map($this->sampleRaw(['createdAt' => 1756892447]));
        $expected = Carbon::createFromTimestamp(1756892447)->toDateTimeString();

        $this->assertSame($expected, $result['order']['ordered_at']);
    }

    public function test_map_includes_created_at_and_updated_at(): void
    {
        $result = $this->mapper->map($this->sampleRaw());

        $this->assertArrayHasKey('created_at', $result['order']);
        $this->assertArrayHasKey('updated_at', $result['order']);
        $this->assertNotNull($result['order']['created_at']);
        $this->assertNotNull($result['order']['updated_at']);
    }

    // -------------------------------------------------------------------------
    // map() — item fields
    // -------------------------------------------------------------------------

    public function test_map_returns_correct_number_of_items(): void
    {
        $result = $this->mapper->map($this->sampleRaw());

        $this->assertCount(2, $result['items']);
    }

    public function test_map_injects_order_id_into_each_item(): void
    {
        $result = $this->mapper->map($this->sampleRaw());

        foreach ($result['items'] as $item) {
            $this->assertSame('bafcb60acc6cace1dbad7a4c1592dcbfbf7a46bd', $item['order_id']);
        }
    }

    public function test_map_returns_item_fields(): void
    {
        $result = $this->mapper->map($this->sampleRaw());
        $first  = $result['items'][0];

        $this->assertSame('nesciunt-tempore-vivo', $first['sku']);
        $this->assertSame('Salad',                 $first['name']);
    }

    public function test_map_casts_price_to_float(): void
    {
        $result = $this->mapper->map($this->sampleRaw());

        $this->assertSame(437.79, $result['items'][0]['price']);
        $this->assertSame(270.59, $result['items'][1]['price']);
    }

    public function test_map_casts_quantity_to_integer(): void
    {
        $result = $this->mapper->map($this->sampleRaw());

        $this->assertSame(52611, $result['items'][0]['quantity']);
        $this->assertSame(906,   $result['items'][1]['quantity']);
    }

    public function test_map_rounds_price_to_two_decimal_places(): void
    {
        $raw    = $this->sampleRaw(['items' => [
            ['sku' => 'abc', 'name' => 'Thing', 'price' => '9.999', 'quantity' => '1'],
        ]]);
        $result = $this->mapper->map($raw);

        $this->assertSame(10.0, $result['items'][0]['price']);
    }

    public function test_map_handles_missing_items_key(): void
    {
        $raw = $this->sampleRaw();
        unset($raw['items']);

        $result = $this->mapper->map($raw);

        $this->assertSame([], $result['items']);
    }

    public function test_map_handles_empty_items_array(): void
    {
        $result = $this->mapper->map($this->sampleRaw(['items' => []]));

        $this->assertSame([], $result['items']);
    }

    // -------------------------------------------------------------------------
    // mapMany()
    // -------------------------------------------------------------------------

    public function test_map_many_returns_orders_and_items_keys(): void
    {
        $result = $this->mapper->mapMany([$this->sampleRaw()]);

        $this->assertArrayHasKey('orders', $result);
        $this->assertArrayHasKey('items',  $result);
    }

    public function test_map_many_returns_one_order_per_raw_entry(): void
    {
        $raw    = $this->sampleRaw();
        $raw2   = $this->sampleRaw(['orderId' => 'another-order-id', 'id' => '99']);
        $result = $this->mapper->mapMany([$raw, $raw2]);

        $this->assertCount(2, $result['orders']);
    }

    public function test_map_many_flattens_items_from_all_orders(): void
    {
        // First order has 2 items, second has 1 item → 3 total
        $raw1 = $this->sampleRaw();
        $raw2 = $this->sampleRaw([
            'orderId' => 'second-order-id',
            'id'      => '99',
            'items'   => [
                ['sku' => 'only-item', 'name' => 'Book', 'price' => '12.00', 'quantity' => '1'],
            ],
        ]);

        $result = $this->mapper->mapMany([$raw1, $raw2]);

        $this->assertCount(3, $result['items']);
    }

    public function test_map_many_returns_empty_arrays_for_empty_input(): void
    {
        $result = $this->mapper->mapMany([]);

        $this->assertSame(['orders' => [], 'items' => []], $result);
    }

    public function test_map_many_items_carry_correct_order_ids(): void
    {
        $raw1 = $this->sampleRaw(['orderId' => 'order-aaa', 'items' => [
            ['sku' => 'sku-1', 'name' => 'A', 'price' => '1.00', 'quantity' => '1'],
        ]]);
        $raw2 = $this->sampleRaw(['orderId' => 'order-bbb', 'items' => [
            ['sku' => 'sku-2', 'name' => 'B', 'price' => '2.00', 'quantity' => '1'],
        ]]);

        $result = $this->mapper->mapMany([$raw1, $raw2]);

        $this->assertSame('order-aaa', $result['items'][0]['order_id']);
        $this->assertSame('order-bbb', $result['items'][1]['order_id']);
    }
}
