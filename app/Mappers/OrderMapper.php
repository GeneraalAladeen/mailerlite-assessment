<?php

namespace App\Mappers;

use Carbon\Carbon;

class OrderMapper
{
    /**
     * Transform a single raw API order into separated order and items arrays.
     *
     * @param  array<string, mixed> $raw
     * @return array{order: array<string, mixed>, items: list<array<string, mixed>>}
     */
    public function map(array $raw): array
    {
        $now = now()->toDateTimeString();

        return [
            'order' => [
                'order_id'       => (string) $raw['orderId'],
                'currency'       => (string) $raw['currency'],
                'customer_name'  => (string) $raw['customer']['name'],
                'customer_email' => (string) $raw['customer']['email'],
                'customer_city'  => (string) $raw['customer']['city'],
                'customer_phone' => (string) $raw['customer']['phone'],
                'ordered_at'     => Carbon::createFromTimestamp((int) $raw['createdAt'])->toDateTimeString(),
                'created_at'     => $now,
                'updated_at'     => $now,
            ],
            'items' => array_map(fn (array $item) => [
                'order_id'   => (string) $raw['orderId'],
                'sku'        => (string) $item['sku'],
                'name'       => (string) $item['name'],
                'price'      => round((float) $item['price'], 2),
                'quantity'   => (int) $item['quantity'],
                'created_at' => $now,
                'updated_at' => $now,
            ], $raw['items'] ?? []),
        ];
    }

    /**
     * Map an entire page of raw API orders.
     * Returns flattened orders and items arrays ready for bulk upsert.
     *
     * @param  list<array<string, mixed>> $rawOrders
     * @return array{orders: list<array<string, mixed>>, items: list<array<string, mixed>>}
     */
    public function mapMany(array $rawOrders): array
    {
        $orders = [];
        $items  = [];

        foreach ($rawOrders as $raw) {
            $mapped   = $this->map($raw);
            $orders[] = $mapped['order'];
            array_push($items, ...$mapped['items']);
        }

        return ['orders' => $orders, 'items' => $items];
    }
}
