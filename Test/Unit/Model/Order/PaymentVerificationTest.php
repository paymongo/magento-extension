<?php

declare(strict_types=1);

namespace PayMongo\Payment\Test\Unit\Model\Order;

use PayMongo\Payment\Logger\Logger;
use PayMongo\Payment\Model\Order\CheckoutStart;
use PayMongo\Payment\Model\Order\PaymentVerification;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the checks every path runs before marking an order paid: the order was paid with
 * PayMongo, the payment is for the order's own stored checkout, and it is the order's grand
 * total in its currency.
 *
 * @package   PayMongo\Payment
 * @author    DevTeam <support@devteam.com>
 * @copyright Copyright (c) 2026 PayMongo Philippines, Inc.
 * @license   MIT
 */
class PaymentVerificationTest extends TestCase
{
    /** @var PaymentVerification */
    private PaymentVerification $verification;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->verification = new PaymentVerification(
            $this->createStub(NotifierInterface::class),
            $this->createStub(Logger::class)
        );
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function methods(): array
    {
        return [
            'all-in-one'     => ['paymongo', true],
            'card'           => ['paymongo_card', true],
            'gcash'          => ['paymongo_gcash', true],
            'check / money'  => ['checkmo', false],
            'bank transfer'  => ['banktransfer', false],
            'cash on delivery' => ['cashondelivery', false],
            'look-alike'     => ['paymongofake', false],
        ];
    }

    /**
     * @param string $method
     * @param bool $expected
     * @return void
     */
    #[DataProvider('methods')]
    public function testIsPaymongoOrder(string $method, bool $expected): void
    {
        $payment = $this->createStub(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $order = $this->createStub(Order::class);
        $order->method('getPayment')->willReturn($payment);

        $this->assertSame($expected, $this->verification->isPaymongoOrder($order));
    }

    /**
     * @return array<string, array{?string, ?string, array<int, array<string, string>>, ?string, ?string, ?array}>
     */
    public static function checkouts(): array
    {
        $earlier = [['session' => 'cs_old', 'intent' => 'pi_old']];

        return [
            'current intent' => ['pi_7', 'cs_7', [], 'pi_7', null, ['intent' => 'pi_7', 'session' => null]],
            'current session' => ['pi_7', 'cs_7', [], null, 'cs_7', ['intent' => null, 'session' => 'cs_7']],
            'intent and session' => ['pi_7', 'cs_7', [], 'pi_7', 'cs_7', ['intent' => 'pi_7', 'session' => 'cs_7']],
            'earlier page' => [
                'pi_7', 'cs_7', $earlier, 'pi_old', 'cs_old', ['intent' => 'pi_old', 'session' => 'cs_old'],
            ],
            'session unknown to an order with none' => [
                'pi_7', null, [], 'pi_7', 'cs_x', ['intent' => 'pi_7', 'session' => null],
            ],
            'another site\'s intent' => ['pi_7', 'cs_7', [], 'pi_x', null, null],
            'another site\'s session' => ['pi_7', 'cs_7', [], null, 'cs_x', null],
            'own intent, other session' => ['pi_7', 'cs_7', [], 'pi_7', 'cs_x', null],
            'no checkout stored' => [null, null, [], 'pi_x', 'cs_x', null],
            'event names nothing' => ['pi_7', 'cs_7', [], null, null, null],
            'empty IDs' => ['pi_7', 'cs_7', [], '', '', null],
            'intent only, order has session only' => [null, 'cs_7', [], 'pi_7', null, null],
        ];
    }

    /**
     * @param string|null $storedIntent
     * @param string|null $storedSession
     * @param array<int, array<string, string>> $previous
     * @param string|null $eventIntent
     * @param string|null $eventSession
     * @param array{intent: ?string, session: ?string}|null $expected
     * @return void
     */
    #[DataProvider('checkouts')]
    public function testMatchCheckout(
        ?string $storedIntent,
        ?string $storedSession,
        array $previous,
        ?string $eventIntent,
        ?string $eventSession,
        ?array $expected
    ): void {
        $payment = $this->createStub(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnMap([
            ['paymongo_payment_intent_id', $storedIntent],
            ['paymongo_checkout_session_id', $storedSession],
            [CheckoutStart::PREVIOUS_CHECKOUTS_KEY, $previous],
        ]);
        $order = $this->createStub(Order::class);
        $order->method('getPayment')->willReturn($payment);

        $this->assertSame($expected, $this->verification->matchCheckout($order, $eventIntent, $eventSession));
    }

    /**
     * @return array<string, array{float, ?int, ?string, bool}>
     */
    public static function amounts(): array
    {
        return [
            'exact'              => [1250.50, 125050, 'PHP', true],
            'lower-case currency' => [1250.50, 125050, 'php', true],
            'float rounding'     => [0.1 + 0.2, 30, 'PHP', true],
            'one centavo short'  => [1250.50, 125049, 'PHP', false],
            'one centavo over'   => [1250.50, 125051, 'PHP', false],
            'another currency'   => [1250.50, 125050, 'USD', false],
            'amount unknown'     => [1250.50, null, 'PHP', false],
            'currency unknown'   => [1250.50, 125050, null, false],
            'zero for zero'      => [0.0, 0, 'PHP', true],
        ];
    }

    /**
     * @param float $grandTotal
     * @param int|null $amount
     * @param string|null $currency
     * @param bool $expected
     * @return void
     */
    #[DataProvider('amounts')]
    public function testAmountMatches(float $grandTotal, ?int $amount, ?string $currency, bool $expected): void
    {
        $order = $this->createStub(Order::class);
        $order->method('getGrandTotal')->willReturn($grandTotal);
        $order->method('getOrderCurrencyCode')->willReturn('PHP');

        $this->assertSame($expected, $this->verification->amountMatches($order, $amount, $currency));
    }

    /**
     * A mismatch holds the order, notes what PayMongo took against the order total, and raises a
     * critical admin message.
     *
     * @return void
     */
    public function testHoldForMismatch(): void
    {
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())->method('addCritical')->with(
            'PayMongo payment does not match order #000000007',
            $this->stringContains('PHP 900.00')
        );
        $verification = new PaymentVerification($notifier, $this->createStub(Logger::class));

        $order = $this->createMock(Order::class);
        $order->method('getIncrementId')->willReturn('000000007');
        $order->method('getGrandTotal')->willReturn(1000.00);
        $order->method('getOrderCurrencyCode')->willReturn('PHP');
        $order->method('canHold')->willReturn(true);
        $order->expects($this->once())->method('hold');
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn ($comment): bool => str_contains((string) $comment, 'PHP 900.00 (pay_7)')
                && str_contains((string) $comment, 'the order total is PHP 1,000.00')
                && str_contains((string) $comment, 'then remove the hold and cancel the order')
        ));

        $this->assertTrue($verification->holdForMismatch($order, 90000, 'PHP', 'pay_7'));
    }

    /**
     * The same mismatched payment is reported once. Reported again (the webhook's second event, the
     * customer's return, Refresh, or after the admin removed the hold), the order is left as it is:
     * no second hold, comment or System Message.
     *
     * @return void
     */
    public function testAMismatchIsReportedOncePerPayment(): void
    {
        $info = [];
        $payment = $this->createStub(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(static function ($key) use (&$info) {
            return $info[$key] ?? null;
        });
        $payment->method('setAdditionalInformation')->willReturnCallback(
            static function ($key, $value) use (&$info, $payment) {
                $info[$key] = $value;
                return $payment;
            }
        );
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->exactly(2))->method('addCritical');
        $verification = new PaymentVerification($notifier, $this->createStub(Logger::class));

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getGrandTotal')->willReturn(1000.00);
        $order->method('getOrderCurrencyCode')->willReturn('PHP');
        $order->method('canHold')->willReturn(true);
        $order->expects($this->exactly(2))->method('hold');
        $order->expects($this->exactly(2))->method('addCommentToStatusHistory');

        $this->assertTrue($verification->holdForMismatch($order, 90000, 'PHP', 'pay_7'));
        $this->assertFalse($verification->holdForMismatch($order, 90000, 'PHP', 'pay_7'));
        // A different payment is a new problem, and is reported.
        $this->assertTrue($verification->holdForMismatch($order, 50000, 'PHP', 'pay_8'));
    }

    /**
     * The payment is known by the order's payment intent: a path that only knows the intent and one
     * that also knows the payment ID report the same payment once.
     *
     * @return void
     */
    public function testAMismatchIsKnownByThePaymentIntent(): void
    {
        $info = ['paymongo_payment_intent_id' => 'pi_7'];
        $payment = $this->createStub(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(static function ($key) use (&$info) {
            return $info[$key] ?? null;
        });
        $payment->method('setAdditionalInformation')->willReturnCallback(
            static function ($key, $value) use (&$info, $payment) {
                $info[$key] = $value;
                return $payment;
            }
        );
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())->method('addCritical');
        $verification = new PaymentVerification($notifier, $this->createStub(Logger::class));

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getGrandTotal')->willReturn(1000.00);
        $order->method('getOrderCurrencyCode')->willReturn('PHP');
        $order->method('canHold')->willReturn(true);
        $order->expects($this->once())->method('hold');

        $this->assertTrue($verification->holdForMismatch($order, 90000, 'PHP', 'pi_7'));
        $this->assertFalse($verification->holdForMismatch($order, 90000, 'PHP', 'pay_7'));
    }

    /**
     * An order that cannot be held still gets the comment and alert, and the failed hold is logged.
     *
     * @return void
     */
    public function testAnOrderThatCannotBeHeldIsStillReported(): void
    {
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->once())->method('warning')
            ->with('PayMongo payment mismatch: the order could not be put on hold');
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())->method('addCritical');
        $verification = new PaymentVerification($notifier, $logger);

        $order = $this->createMock(Order::class);
        $order->method('getGrandTotal')->willReturn(1000.00);
        $order->method('getOrderCurrencyCode')->willReturn('PHP');
        $order->method('canHold')->willReturn(false);
        $order->expects($this->never())->method('hold');
        $order->expects($this->once())->method('addCommentToStatusHistory');

        $this->assertTrue($verification->holdForMismatch($order, 90000, 'PHP', 'pay_7'));
    }
}
