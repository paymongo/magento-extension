<?php

declare(strict_types=1);

namespace PayMongo\Payment\Test\Unit\Controller\Payment;

use PayMongo\Payment\Controller\Payment\Success;
use PayMongo\Payment\Logger\Logger;
use PayMongo\Payment\Model\Order\CaptureMode;
use PayMongo\Payment\Model\Order\PaidCancelledOrder;
use PayMongo\Payment\Model\Order\PaymentCapture;
use PayMongo\Payment\Model\Order\PaymentConfirmation;
use PayMongo\Payment\Model\Order\PaymentVerification;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Service\InvoiceService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Covers the customer's return from PayMongo once the payment is confirmed: a payment of the
 * order's grand total confirms the order, and any other amount puts it on hold, keeping the
 * payment's IDs for the admin to check and refund.
 *
 * @package   PayMongo\Payment
 * @author    DevTeam <support@devteam.com>
 * @copyright Copyright (c) 2026 PayMongo Philippines, Inc.
 * @license   MIT
 */
class SuccessTest extends TestCase
{
    /** @var OrderRepositoryInterface&MockObject */
    private OrderRepositoryInterface $orderRepository;

    /** @var InvoiceService&MockObject */
    private InvoiceService $invoiceService;

    /** @var OrderSender&MockObject */
    private OrderSender $orderSender;

    /** @var NotifierInterface A stub unless a test replaces it with a mock */
    private NotifierInterface $notifier;

    /** @var OrderFactory */
    private OrderFactory $orderFactory;

    /** @var array<string, mixed> The order's payment additional information */
    private array $info = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->invoiceService = $this->createMock(InvoiceService::class);
        $this->orderSender = $this->createMock(OrderSender::class);
        $this->notifier = $this->createStub(NotifierInterface::class);
        $this->orderFactory = $this->createStub(OrderFactory::class);
    }

    /**
     * A payment that is not the order's total holds the order instead of confirming it, and the
     * payment's IDs are saved with it: they name the payment the admin checks, then refunds or
     * invoices.
     *
     * @return void
     */
    public function testPaymentNotMatchingTheTotalHoldsTheOrderWithItsPaymentIds(): void
    {
        $order = $this->givenOrder();
        $order->expects($this->once())->method('hold');
        $order->expects($this->never())->method('setState');
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn ($comment): bool => str_contains((string) $comment, 'ACTION NEEDED')
        ));
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->notifier->expects($this->once())->method('addCritical');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderSender->expects($this->never())->method('send');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->finalize(90000, 'PHP');

        $this->assertSame('pi_7', $this->info['paymongo_payment_intent_id']);
        $this->assertSame('pay_7', $this->info['paymongo_payment_id']);
    }

    /**
     * An Authorize Only card held for a different amount from the total is held as an authorised
     * order, recorded as not captured with the card still held, and the comment says to cancel
     * rather than refund.
     *
     * @return void
     */
    public function testCardHoldNotMatchingTheTotalIsHeldAndNeverCaptured(): void
    {
        $order = $this->givenOrder();
        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $order->expects($this->once())->method('hold');
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn ($comment): bool => str_contains((string) $comment, 'PayMongo authorised PHP 900.00')
                && str_contains((string) $comment, 'pi_7')
                && !str_contains((string) $comment, 'refund')
        ));
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->notifier->expects($this->once())->method('addCritical');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderSender->expects($this->never())->method('send');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->finalize(90000, 'PHP', true);

        $this->assertSame(PaymentCapture::RESULT_NOT_CAPTURED, $this->info[PaymentCapture::RESULT_KEY]);
        $this->assertSame(PaymentCapture::HELD_STATUS, $this->info[PaymentCapture::STATUS_KEY]);
        $this->assertSame('pi_7', $this->info['paymongo_payment_intent_id']);
    }

    /**
     * A payment of the order's total confirms it.
     *
     * @return void
     */
    public function testPaymentOfTheOrderTotalConfirmsTheOrder(): void
    {
        $order = $this->givenOrder();
        $order->expects($this->never())->method('hold');
        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderSender->expects($this->once())->method('send')->with($order);
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->finalize(100000, 'PHP');

        $this->assertSame('pay_7', $this->info['paymongo_payment_id']);
    }

    /**
     * A PHP 1,000.00 order awaiting payment, as re-read inside the lock. It cannot be invoiced, so
     * a confirmation only changes its state and sends the email.
     *
     * @return Order&MockObject
     */
    private function givenOrder(): Order
    {
        $payment = $this->createStub(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            fn (string $key) => $this->info[$key] ?? null
        );
        $payment->method('setAdditionalInformation')->willReturnCallback(
            function (string $key, $value) use ($payment) {
                $this->info[$key] = $value;
                return $payment;
            }
        );

        $order = $this->createMock(Order::class);
        $order->method('load')->willReturnSelf();
        $order->method('getId')->willReturn(7);
        $order->method('getEntityId')->willReturn(7);
        $order->method('getIncrementId')->willReturn('000000007');
        $order->method('getState')->willReturn(Order::STATE_PENDING_PAYMENT);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getGrandTotal')->willReturn(1000.00);
        $order->method('getOrderCurrencyCode')->willReturn('PHP');
        $order->method('canHold')->willReturn(true);
        $order->method('canInvoice')->willReturn(false);
        $this->orderFactory->method('create')->willReturn($order);

        return $order;
    }

    /**
     * Run the confirmation the controller does once PayMongo reports the session paid.
     *
     * @param int $amount In centavos
     * @param string $currency
     * @param bool $isAuthorizeOnly
     * @return void
     */
    private function finalize(int $amount, string $currency, bool $isAuthorizeOnly = false): void
    {
        $lockManager = $this->createStub(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(true);

        $controller = new Success(
            $this->createStub(RequestInterface::class),
            $this->createStub(PaymentConfirmation::class),
            $this->orderRepository,
            $this->invoiceService,
            $this->createStub(TransactionFactory::class),
            $this->orderSender,
            $this->createStub(ResultFactory::class),
            $this->createStub(ManagerInterface::class),
            $this->createStub(CaptureMode::class),
            $this->createStub(Logger::class),
            $lockManager,
            $this->orderFactory,
            $this->createStub(PaidCancelledOrder::class),
            new PaymentVerification($this->notifier, $this->createStub(Logger::class))
        );

        (new \ReflectionMethod($controller, 'finalizeUnderLock'))->invoke(
            $controller,
            $this->orderFactory->create(),
            $isAuthorizeOnly,
            'pi_7',
            'pay_7',
            $amount,
            $currency
        );
    }
}
