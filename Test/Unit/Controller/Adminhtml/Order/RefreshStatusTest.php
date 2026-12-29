<?php

declare(strict_types=1);

namespace PayMongo\Payment\Test\Unit\Controller\Adminhtml\Order;

use PayMongo\Payment\Controller\Adminhtml\Order\RefreshStatus;
use PayMongo\Payment\Logger\Logger;
use PayMongo\Payment\Model\Order\CaptureMode;
use PayMongo\Payment\Model\Order\PaymentCapture;
use PayMongo\Payment\Model\Order\PaymentConfirmation;
use PayMongo\Payment\Model\Order\PaymentVerification;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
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
 * Covers the guards in the admin "Refresh from PayMongo" button, where PYM-27's bug was:
 * an order that is not awaiting payment, or that PayMongo has no payment for, must be left
 * exactly as it is, and confirming one must not race the webhook into a second invoice.
 * A payment that is not the order's grand total puts the order on hold instead of confirming it.
 *
 * @package   PayMongo\Payment
 * @author    DevTeam <support@devteam.com>
 * @copyright Copyright (c) 2026 PayMongo Philippines, Inc.
 * @license   MIT
 */
class RefreshStatusTest extends TestCase
{
    /** @var PaymentConfirmation&MockObject */
    private PaymentConfirmation $paymentConfirmation;

    /** @var OrderRepositoryInterface&MockObject */
    private OrderRepositoryInterface $orderRepository;

    /** @var OrderFactory&MockObject */
    private OrderFactory $orderFactory;

    /** @var InvoiceService&MockObject */
    private InvoiceService $invoiceService;

    /** @var LockManagerInterface&MockObject */
    private LockManagerInterface $lockManager;

    /** @var ManagerInterface&MockObject */
    private ManagerInterface $messageManager;

    /** @var NotifierInterface A stub unless a test replaces it with a mock */
    private NotifierInterface $notifier;

    /** @var Context */
    private Context $context;

    /** @var RefreshStatus */
    private RefreshStatus $controller;

    /** @var Payment|null The re-read order's payment, if a test sets one */
    private ?Payment $freshPayment = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->paymentConfirmation = $this->createMock(PaymentConfirmation::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->orderFactory = $this->createMock(OrderFactory::class);
        $this->invoiceService = $this->createMock(InvoiceService::class);
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->notifier = $this->createStub(NotifierInterface::class);

        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['order_id', null, '7']]);

        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        $this->context = $this->createStub(Context::class);
        $this->context->method('getRequest')->willReturn($request);
        $this->context->method('getMessageManager')->willReturn($this->messageManager);
        $this->context->method('getResultRedirectFactory')->willReturn($redirectFactory);

        $this->buildController();
    }

    /**
     * @return void
     */
    private function buildController(): void
    {
        $this->controller = new RefreshStatus(
            $this->context,
            $this->paymentConfirmation,
            $this->orderRepository,
            $this->orderFactory,
            $this->invoiceService,
            $this->createStub(TransactionFactory::class),
            $this->createStub(OrderSender::class),
            $this->createStub(CaptureMode::class),
            $this->lockManager,
            $this->createStub(Logger::class),
            new PaymentVerification($this->notifier, $this->createStub(Logger::class))
        );
    }

    /**
     * A cancelled, closed or completed order is never sent to PayMongo at all.
     *
     * @return void
     */
    public function testOrderNotAwaitingPaymentMakesNoApiCall(): void
    {
        $this->givenOrder(Order::STATE_CANCELED);
        $this->paymentConfirmation->expects($this->never())->method('checkCheckoutSession');
        $this->paymentConfirmation->expects($this->never())->method('checkPaymentIntent');
        $this->lockManager->expects($this->never())->method('lock');
        $this->orderFactory->expects($this->never())->method('create');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addNoticeMessage');

        $this->controller->execute();
    }

    /**
     * The reported bug: an order PayMongo has no payment for is not saved or invoiced.
     *
     * @return void
     */
    public function testUnpaidOrderIsLeftUnchanged(): void
    {
        $this->givenOrder(Order::STATE_NEW);
        $this->paymentConfirmation->expects($this->once())->method('checkCheckoutSession')
            ->with('cs_7', 1)
            ->willReturn($this->confirmation(false, 'active'));

        $this->lockManager->expects($this->never())->method('lock');
        $this->orderFactory->expects($this->never())->method('create');
        $this->orderRepository->expects($this->never())->method('save');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addWarningMessage')->with(
            $this->callback(static fn ($message): bool => str_contains((string) $message, 'has not received payment'))
        );

        $this->controller->execute();
    }

    /**
     * While the webhook (or the customer's return) holds the order's lock, Refresh leaves the
     * order alone instead of confirming it a second time.
     *
     * @return void
     */
    public function testOrderIsLeftAloneWhenTheLockIsHeld(): void
    {
        $this->givenOrder(Order::STATE_NEW);
        $this->paymentConfirmation->expects($this->once())->method('checkCheckoutSession')
            ->with('cs_7', 1)
            ->willReturn($this->confirmation(true, 'paid'));

        // An admin action waits 10 seconds, not the webhook's 30, so it answers before PHP's time limit.
        $this->lockManager->expects($this->once())->method('lock')
            ->with('paymongo_order_000000007', 10)
            ->willReturn(false);
        $this->lockManager->expects($this->never())->method('unlock');
        $this->orderFactory->expects($this->never())->method('create');
        $this->orderRepository->expects($this->never())->method('save');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addWarningMessage')->with(
            $this->callback(static fn ($message): bool => str_contains((string) $message, 'already in progress'))
        );

        $this->controller->execute();
    }

    /**
     * An order the webhook confirmed while Refresh waited for the lock is seen on the re-read
     * inside the lock and not invoiced again.
     *
     * @return void
     */
    public function testOrderAlreadyProcessingOnTheReReadIsSkipped(): void
    {
        $this->givenOrder(Order::STATE_NEW);
        $this->paymentConfirmation->expects($this->once())->method('checkCheckoutSession')
            ->with('cs_7', 1)
            ->willReturn($this->confirmation(true, 'paid'));
        $this->lockManager->expects($this->once())->method('lock')->willReturn(true);
        $this->lockManager->expects($this->once())->method('unlock');

        $fresh = $this->createStub(Order::class);
        $fresh->method('load')->willReturnSelf();
        $fresh->method('getId')->willReturn(7);
        $fresh->method('getIncrementId')->willReturn('000000007');
        $fresh->method('getState')->willReturn(Order::STATE_PROCESSING);
        $this->orderFactory->expects($this->once())->method('create')->willReturn($fresh);

        $this->orderRepository->expects($this->never())->method('save');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addNoticeMessage')->with(
            $this->callback(static fn ($message): bool => str_contains((string) $message, 'already in Processing'))
        );

        $this->controller->execute();
    }

    /**
     * A payment of the order's grand total confirms the order.
     *
     * @return void
     */
    public function testPaymentOfTheOrderTotalConfirmsTheOrder(): void
    {
        $this->givenOrder(Order::STATE_PENDING_PAYMENT);
        $this->paymentConfirmation->expects($this->once())->method('checkCheckoutSession')
            ->willReturn($this->confirmation(true, 'paid'));
        $this->lockManager->expects($this->once())->method('lock')->willReturn(true);
        $fresh = $this->givenReReadOrder(Order::STATE_PENDING_PAYMENT, 1000.00);
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->buildController();

        $fresh->expects($this->never())->method('hold');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $fresh->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $this->orderRepository->expects($this->once())->method('save')->with($fresh);
        $this->notifier->expects($this->never())->method('addCritical');
        $this->messageManager->expects($this->once())->method('addSuccessMessage');

        $this->controller->execute();
    }

    /**
     * A payment that is not the order's grand total puts the order on hold, alerts the admin and
     * creates no invoice.
     *
     * @return array<string, array{int, string}>
     */
    public static function mismatchedPayments(): array
    {
        return [
            'less than the total' => [90000, 'PHP'],
            'more than the total' => [110000, 'PHP'],
            'another currency'    => [100000, 'USD'],
        ];
    }

    /**
     * @param int $amount
     * @param string $currency
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mismatchedPayments')]
    public function testPaymentNotMatchingTheTotalPutsTheOrderOnHold(int $amount, string $currency): void
    {
        $this->givenOrder(Order::STATE_PENDING_PAYMENT);
        $this->paymentConfirmation->expects($this->once())->method('checkCheckoutSession')
            ->willReturn(['amount' => $amount, 'currency' => $currency] + $this->confirmation(true, 'paid'));
        $this->lockManager->expects($this->once())->method('lock')->willReturn(true);
        $fresh = $this->givenReReadOrder(Order::STATE_PENDING_PAYMENT, 1000.00);
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->buildController();

        $fresh->expects($this->once())->method('hold');
        $fresh->expects($this->never())->method('setState');
        $fresh->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn ($comment): bool => str_contains((string) $comment, 'ACTION NEEDED')
                && str_contains((string) $comment, 'PHP 1,000.00')
        ));
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderRepository->expects($this->once())->method('save')->with($fresh);
        $this->notifier->expects($this->once())->method('addCritical');
        $this->messageManager->expects($this->once())->method('addWarningMessage')->with(
            $this->callback(static fn ($message): bool => str_contains((string) $message, 'put on hold'))
        );

        $this->controller->execute();
    }

    /**
     * An Authorize Only card held for a different amount from the total is held as an authorised
     * order and recorded as not captured with the card still held, so nothing captures it later.
     *
     * @return void
     */
    public function testCardHoldNotMatchingTheTotalIsHeldAndNeverCaptured(): void
    {
        $this->givenOrder(Order::STATE_PENDING_PAYMENT);
        $this->paymentConfirmation->expects($this->once())->method('checkCheckoutSession')->willReturn(
            ['amount' => 90000, 'authorized' => true, 'pi_status' => 'awaiting_capture']
            + $this->confirmation(true, 'paid')
        );
        $this->lockManager->expects($this->once())->method('lock')->willReturn(true);
        $fresh = $this->givenReReadOrder(Order::STATE_PENDING_PAYMENT, 1000.00);
        $info = [];
        $payment = $this->createStub(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static function (string $key) use (&$info) {
                return $info[$key] ?? null;
            }
        );
        $payment->method('setAdditionalInformation')->willReturnCallback(
            static function (string $key, $value) use (&$info, $payment) {
                $info[$key] = $value;
                return $payment;
            }
        );
        $this->freshPayment = $payment;
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->buildController();

        $fresh->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $fresh->expects($this->once())->method('hold');
        $fresh->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn ($comment): bool => str_contains((string) $comment, 'PayMongo authorised PHP 900.00')
                && str_contains((string) $comment, 'pi_7')
                && !str_contains((string) $comment, 'refund')
        ));
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderRepository->expects($this->once())->method('save')->with($fresh);
        $this->notifier->expects($this->once())->method('addCritical');
        $this->messageManager->expects($this->once())->method('addWarningMessage')->with($this->callback(
            static fn ($message): bool => str_contains((string) $message, 'on the customer\'s card')
                && str_contains((string) $message, 'will not be captured')
        ));

        $this->controller->execute();

        $this->assertSame(PaymentCapture::RESULT_NOT_CAPTURED, $info[PaymentCapture::RESULT_KEY] ?? null);
        $this->assertSame(PaymentCapture::HELD_STATUS, $info[PaymentCapture::STATUS_KEY] ?? null);
    }

    /**
     * The order as re-read inside the lock.
     *
     * @param string $state
     * @param float $grandTotal
     * @return Order&MockObject
     */
    private function givenReReadOrder(string $state, float $grandTotal): Order
    {
        $fresh = $this->createMock(Order::class);
        $fresh->method('load')->willReturnSelf();
        $fresh->method('getId')->willReturn(7);
        $fresh->method('getIncrementId')->willReturn('000000007');
        $fresh->method('getState')->willReturn($state);
        $fresh->method('getGrandTotal')->willReturn($grandTotal);
        $fresh->method('getOrderCurrencyCode')->willReturn('PHP');
        $fresh->method('canHold')->willReturn(true);
        $fresh->method('getPayment')->willReturnCallback(
            fn () => $this->freshPayment ??= $this->createStub(Payment::class)
        );
        $this->orderFactory->expects($this->once())->method('create')->willReturn($fresh);

        return $fresh;
    }

    /**
     * @param string $state
     * @return void
     */
    private function givenOrder(string $state): void
    {
        $payment = $this->createStub(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnMap([
            ['paymongo_checkout_session_id', 'cs_7'],
            ['paymongo_payment_intent_id', 'pi_7'],
        ]);

        $order = $this->createStub(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn($state);
        $order->method('getIncrementId')->willReturn('000000007');
        $order->method('getEntityId')->willReturn(7);
        $order->method('getStoreId')->willReturn(1);

        $this->orderRepository->method('get')->with(7)->willReturn($order);
    }

    /**
     * @param bool $confirmed
     * @param string $status
     * @return array
     */
    private function confirmation(bool $confirmed, string $status): array
    {
        return [
            'confirmed' => $confirmed,
            'authorized' => false,
            'status' => $status,
            'payment_intent_id' => 'pi_7',
            'payment_id' => $confirmed ? 'pay_7' : null,
            'pi_status' => $confirmed ? 'succeeded' : 'awaiting_payment_method',
            'amount' => $confirmed ? 100000 : null,
            'currency' => 'PHP',
        ];
    }
}
