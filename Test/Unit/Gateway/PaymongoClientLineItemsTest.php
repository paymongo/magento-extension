<?php

declare(strict_types=1);

namespace PayMongo\Payment\Test\Unit\Gateway;

use PayMongo\Payment\Gateway\PaymongoClient;
use PayMongo\Payment\Helper\Config;
use PayMongo\Payment\Logger\Logger;
use PayMongo\Payment\Model\Order\PaymentReference;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the amount a checkout session asks PayMongo to charge: always the order's grand total.
 * The items are listed when their prices, discounts and shipping add up to it. When they don't
 * (store credit, gift cards, reward points, gift wrapping, fixed product tax, fees, tax rounding),
 * the order is sent as one line for the grand total, so the customer is never over- or undercharged.
 *
 * @package   PayMongo\Payment
 * @author    DevTeam <support@devteam.com>
 * @copyright Copyright (c) 2026 PayMongo Philippines, Inc.
 * @license   MIT
 */
class PaymongoClientLineItemsTest extends TestCase
{
    /** @var array<string, mixed>|null The decoded body of the last POST */
    private ?array $sentPayload = null;

    /** @var PaymongoClient */
    private PaymongoClient $client;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $curl = $this->createStub(Curl::class);
        $curl->method('post')->willReturnCallback(function (string $url, string $body): void {
            $this->sentPayload = json_decode($body, true);
        });
        $curl->method('getStatus')->willReturn(200);
        $curl->method('getBody')->willReturn('{"data":{"id":"cs_41"}}');
        $curl->method('getHeaders')->willReturn([]);

        $config = $this->createStub(Config::class);
        $config->method('getSecretKey')->willReturn('sk_test_41');

        $paymentReference = $this->createStub(PaymentReference::class);
        $paymentReference->method('build')->willReturn('MGN-000000041');
        $paymentReference->method('buildDescription')->willReturn('Magento Order #MGN-000000041');

        $this->client = new PaymongoClient(
            $config,
            $curl,
            new Json(),
            $this->createStub(Logger::class),
            $this->createStub(UrlInterface::class),
            $paymentReference
        );
    }

    /**
     * Items, their discounts and shipping that add up to the grand total are listed as they are.
     *
     * @return void
     */
    public function testItemsThatAddUpToTheTotalAreListed(): void
    {
        // 2 x 450.00 less a 90.00 discount, plus 125.00 shipping = 935.00
        $order = $this->order(935.00, [$this->item('Bucket Hat', 450.00, 2, 90.00)], 125.00);

        $this->client->createCheckoutSession($order, 'gcash');

        $this->assertSame(
            [
                ['name' => 'Bucket Hat (-₱90.00)', 'quantity' => 2, 'amount' => 40500, 'currency' => 'PHP'],
                ['name' => 'Shipping - Flat Rate', 'quantity' => 1, 'amount' => 12500, 'currency' => 'PHP'],
            ],
            $this->sentPayload['data']['attributes']['line_items']
        );
    }

    /**
     * Orders as Magento totals them, with the lines PayMongo must be sent for each.
     *
     * Each case is [grand total, items as [name, price incl. tax, qty, discount], shipping incl. tax,
     * shipping discount, expected line items]. VAT is 12%, as in the Philippines.
     *
     * @return array<string, array{float, array<int, array{string, float, int, float}>, float, float, array}>
     */
    public static function ordersWithAdjustedTotals(): array
    {
        $oneLine = static fn (int $centavos): array => [[
            'name' => 'Magento Order #MGN-000000041', 'quantity' => 1, 'amount' => $centavos, 'currency' => 'PHP',
        ]];

        return [
            // 2 x 500.00 + 150.00 shipping - 75.00 off shipping (50% shipping rule) = 1,075.00.
            // The shipping line carries its discount, so the items still add up and are listed.
            'shipping discount' => [
                1075.00,
                [['Tote Bag', 500.00, 2, 0.0]],
                150.00,
                75.00,
                [
                    ['name' => 'Tote Bag', 'quantity' => 2, 'amount' => 50000, 'currency' => 'PHP'],
                    ['name' => 'Shipping - Flat Rate (-₱75.00)', 'quantity' => 1, 'amount' => 7500,
                        'currency' => 'PHP'],
                ],
            ],
            // Discount applied to prices including tax: 1,120.00 - 112.00 (10%) + 100.00 shipping
            // = 1,108.00. The item's discount is netted from its price incl. tax, so it is listed.
            'discount after tax' => [
                1108.00,
                [['Tote Bag', 1120.00, 1, 112.00]],
                100.00,
                0.0,
                [
                    ['name' => 'Tote Bag (-₱112.00)', 'quantity' => 1, 'amount' => 100800, 'currency' => 'PHP'],
                    ['name' => 'Shipping - Flat Rate', 'quantity' => 1, 'amount' => 10000, 'currency' => 'PHP'],
                ],
            ],
            // Discount applied before tax: 1,000.00 excl. VAT less 100.00 (10%) = 900.00, plus 108.00
            // VAT on that, plus 100.00 shipping = 1,108.00. Netting the 100.00 discount from the
            // 1,120.00 price incl. tax gives 1,120.00: the items alone would overcharge by 12.00.
            'discount before tax' => [
                1108.00,
                [['Tote Bag', 1120.00, 1, 100.00]],
                100.00,
                0.0,
                $oneLine(110800),
            ],
            // Prices excluding tax, with VAT rounded per row: 3 x 10.06 = 30.18, plus 3.62 VAT (12% of
            // 30.18 = 3.6216) = 33.80. Each unit's price incl. tax rounds to 11.27, and 3 x 11.27 =
            // 33.81: the items alone would overcharge by one centavo.
            'tax rounded per row' => [
                33.80,
                [['Sticker', 11.27, 3, 0.0]],
                0.0,
                0.0,
                $oneLine(3380),
            ],
            // Fixed product tax of 10.00 per item, which is not in the price incl. tax:
            // 2 x 500.00 + 2 x 10.00 FPT + 100.00 shipping = 1,120.00. The items alone would
            // undercharge by 20.00.
            'fixed product tax' => [
                1120.00,
                [['Tote Bag', 500.00, 2, 0.0]],
                100.00,
                0.0,
                $oneLine(112000),
            ],
            // Adobe Commerce store credit of 300.00: 2 x 500.00 + 100.00 shipping - 300.00 = 800.00.
            // The items alone would overcharge by 300.00.
            'store credit' => [
                800.00,
                [['Tote Bag', 500.00, 2, 0.0]],
                100.00,
                0.0,
                $oneLine(80000),
            ],
            // Adobe Commerce gift card of 250.00: 2 x 500.00 + 100.00 shipping - 250.00 = 850.00.
            'gift card' => [
                850.00,
                [['Tote Bag', 500.00, 2, 0.0]],
                100.00,
                0.0,
                $oneLine(85000),
            ],
        ];
    }

    /**
     * PayMongo is asked for exactly the grand total of an order with a shipping discount, a discount
     * before or after tax, tax rounded per row, fixed product tax, store credit or a gift card. The items are listed when
     * they add up to it, and the order is sent as one line for the grand total when they don't.
     *
     * @param float $grandTotal
     * @param array<int, array{string, float, int, float}> $items
     * @param float $shipping
     * @param float $shippingDiscount
     * @param array $expectedLines
     * @return void
     */
    #[DataProvider('ordersWithAdjustedTotals')]
    public function testCheckoutAmountIsTheGrandTotal(
        float $grandTotal,
        array $items,
        float $shipping,
        float $shippingDiscount,
        array $expectedLines
    ): void {
        $order = $this->order(
            $grandTotal,
            array_map(fn (array $item): Item => $this->item(...$item), $items),
            $shipping,
            $shippingDiscount
        );

        $this->client->createCheckoutSession($order, 'gcash');

        $lines = $this->sentPayload['data']['attributes']['line_items'];
        $this->assertSame($expectedLines, $lines);
        $this->assertSame(
            (int) round($grandTotal * 100),
            array_sum(array_map(static fn (array $line): int => $line['amount'] * $line['quantity'], $lines))
        );
    }

    /**
     * @return array<string, array{float}>
     */
    public static function totalsTheItemsDoNotAddUpTo(): array
    {
        return [
            'reward points lowered it'          => [800.00],
            'gift wrapping or a fee raised it'  => [1060.00],
            'tax rounding left a centavo'       => [1024.99],
        ];
    }

    /**
     * When the items don't add up to the grand total, the order is sent as one line for exactly the
     * grand total.
     *
     * @param float $grandTotal
     * @return void
     */
    #[DataProvider('totalsTheItemsDoNotAddUpTo')]
    public function testOrderIsSentAsOneLineForTheGrandTotal(float $grandTotal): void
    {
        // The items alone come to 2 x 450.00 + 125.00 shipping = 1,025.00
        $order = $this->order($grandTotal, [$this->item('Bucket Hat', 450.00, 2)], 125.00);

        $this->client->createCheckoutSession($order, 'gcash');

        $this->assertSame(
            [[
                'name'     => 'Magento Order #MGN-000000041',
                'quantity' => 1,
                'amount'   => (int) round($grandTotal * 100),
                'currency' => 'PHP',
            ]],
            $this->sentPayload['data']['attributes']['line_items']
        );
    }

    /**
     * An order with nothing to charge is refused before PayMongo is asked, with a message the
     * customer is shown instead of the PayMongo page. It is the one total that cannot be sent.
     *
     * @return void
     */
    public function testOrderWithNoAmountIsRefused(): void
    {
        $order = $this->order(0.00, [$this->item('Bucket Hat', 450.00, 1, 450.00)], 0.0);

        try {
            $this->client->createCheckoutSession($order, 'gcash');
            $this->fail('A checkout session must not be created.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('no amount left to pay', $e->getMessage());
        }
        $this->assertNull($this->sentPayload);
    }

    /**
     * @param float $grandTotal
     * @param array<int, Item> $items
     * @param float $shipping
     * @param float $shippingDiscount
     * @return Order
     */
    private function order(float $grandTotal, array $items, float $shipping, float $shippingDiscount = 0.0): Order
    {
        $order = $this->createStub(Order::class);
        $order->method('getOrderCurrencyCode')->willReturn('PHP');
        $order->method('getAllVisibleItems')->willReturn($items);
        $order->method('getGrandTotal')->willReturn($grandTotal);
        $order->method('getShippingInclTax')->willReturn($shipping);
        $order->method('getShippingDiscountAmount')->willReturn($shippingDiscount);
        $order->method('getShippingDescription')->willReturn('Flat Rate');
        $order->method('getId')->willReturn(41);
        $order->method('getIncrementId')->willReturn('000000041');
        $order->method('getStoreId')->willReturn(1);

        return $order;
    }

    /**
     * @param string $name
     * @param float $priceInclTax
     * @param int $qty
     * @param float $discount The row's discount amount
     * @return Item
     */
    private function item(string $name, float $priceInclTax, int $qty, float $discount = 0.0): Item
    {
        $item = $this->createStub(Item::class);
        $item->method('getName')->willReturn($name);
        $item->method('getPriceInclTax')->willReturn($priceInclTax);
        $item->method('getQtyOrdered')->willReturn((float) $qty);
        $item->method('getDiscountAmount')->willReturn($discount);

        return $item;
    }
}
