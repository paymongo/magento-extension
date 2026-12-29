<?php

declare(strict_types=1);

namespace PayMongo\Payment\Test\Unit\Controller\Payment;

use PayMongo\Payment\Controller\Payment\Webhook;
use PayMongo\Payment\Gateway\PaymongoClient;
use PayMongo\Payment\Helper\Config;
use PayMongo\Payment\Logger\Logger;
use PayMongo\Payment\Model\Order\CaptureMode;
use PayMongo\Payment\Model\Order\PaidCancelledOrder;
use PayMongo\Payment\Model\Order\PaymentCapture;
use PayMongo\Payment\Model\Order\PaymentConfirmation;
use PayMongo\Payment\Model\Order\PaymentReference;
use PayMongo\Payment\Model\Order\PaymentVerification;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Sales\Model\Service\InvoiceService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Covers which orders a payment.paid webhook may confirm. An Authorize Only order is captured
 * when it ships and PayMongo then sends payment.paid for the capture; the order, by then
 * Complete, must not be confirmed again (a "Card authorised" note and a second confirmation
 * email), and a late webhook must not move a cancelled order to Processing. Also covers
 * which payment a webhook names: the paid one, never a declined attempt before it (PYM-31).
 * And a declined attempt: it no longer cancels the order, and a payment for an order that is
 * already cancelled alerts the admin, but only for this store's own checkout (PYM-32).
 * And which payments may confirm an order at all: only one for the order's own stored PayMongo
 * checkout, on an order paid with PayMongo, for the order's grand total. Anything else is
 * ignored, or, for a different amount, puts the order on hold.
 *
 * @package   PayMongo\Payment
 * @author    DevTeam <support@devteam.com>
 * @copyright Copyright (c) 2026 PayMongo Philippines, Inc.
 * @license   MIT
 */
class WebhookTest extends TestCase
{
    /** @var OrderRepositoryInterface&MockObject */
    private OrderRepositoryInterface $orderRepository;

    /** @var OrderCollectionFactory */
    private OrderCollectionFactory $orderCollectionFactory;

    /** @var InvoiceService&MockObject */
    private InvoiceService $invoiceService;

    /** @var OrderSender&MockObject */
    private OrderSender $orderSender;

    /** @var CaptureMode&MockObject */
    private CaptureMode $captureMode;

    /** @var Payment&MockObject The order's payment, set up by givenOrder() */
    private Payment $payment;

    /** @var Logger A stub unless a test replaces it with a mock to check what is logged */
    private Logger $logger;

    /** @var PaidCancelledOrder A stub unless a test replaces it with a mock */
    private PaidCancelledOrder $paidCancelledOrder;

    /** @var OrderStatusHistoryRepositoryInterface A stub unless a test replaces it with a mock */
    private OrderStatusHistoryRepositoryInterface $historyRepository;

    /** @var NotifierInterface A stub unless a test replaces it with a mock */
    private NotifierInterface $notifier;

    /** @var PaymongoClient PayMongo's API, a stub unless a test sets what it answers */
    private PaymongoClient $client;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->orderCollectionFactory = $this->createStub(OrderCollectionFactory::class);
        $this->invoiceService = $this->createMock(InvoiceService::class);
        $this->orderSender = $this->createMock(OrderSender::class);
        $this->captureMode = $this->createMock(CaptureMode::class);
        $this->logger = $this->createStub(Logger::class);
        $this->paidCancelledOrder = $this->createStub(PaidCancelledOrder::class);
        $this->historyRepository = $this->createStub(OrderStatusHistoryRepositoryInterface::class);
        $this->notifier = $this->createStub(NotifierInterface::class);
        $this->client = $this->createStub(PaymongoClient::class);
    }

    /**
     * @return Webhook
     */
    private function controller(?LockManagerInterface $lockManager = null): Webhook
    {
        return new Webhook(
            $this->createStub(RequestInterface::class),
            $this->createStub(JsonFactory::class),
            $this->createStub(Json::class),
            $this->createStub(Config::class),
            $this->createStub(ResourceConnection::class),
            $this->orderRepository,
            $this->orderCollectionFactory,
            $this->invoiceService,
            $this->createStub(TransactionFactory::class),
            $this->orderSender,
            $lockManager ?? $this->createStub(LockManagerInterface::class),
            $this->logger,
            $this->createStub(PaymentReference::class),
            $this->captureMode,
            new PaymentConfirmation($this->client),
            $this->paidCancelledOrder,
            $this->historyRepository,
            new PaymentVerification($this->notifier, $this->createStub(Logger::class))
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function settledStates(): array
    {
        return [
            'already confirmed' => [Order::STATE_PROCESSING],
            'captured on shipment' => [Order::STATE_COMPLETE],
            'refunded' => [Order::STATE_CLOSED],
            'cancelled' => [Order::STATE_CANCELED],
        ];
    }

    /**
     * An order that is no longer awaiting payment keeps its state and gets no note, invoice
     * or email, but a missing PayMongo payment ID is still saved for refunds and reconciliation.
     *
     * @param string $state
     * @return void
     */
    #[DataProvider('settledStates')]
    public function testOrderNoLongerAwaitingPaymentIsNotConfirmedAgain(string $state): void
    {
        $order = $this->givenOrder($state, null, 'pi_7');
        $this->expectNotConfirmedAgain($order);
        $this->expectPaymentIdSaved('pay_7');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->processPaymentPaid('pay_7', 'pi_7');
    }

    /**
     * A duplicate webhook for an order that already has its payment ID saves nothing.
     *
     * @return void
     */
    public function testNothingIsSavedWhenThePaymentIdIsAlreadyStored(): void
    {
        $order = $this->givenOrder(Order::STATE_COMPLETE, 'pay_7', 'pi_7');
        $this->expectNotConfirmedAgain($order);
        $this->payment->expects($this->never())->method('setAdditionalInformation');
        $this->orderRepository->expects($this->never())->method('save');

        $this->processPaymentPaid('pay_7', 'pi_7');
    }

    /**
     * A stored payment ID is never replaced, even by a later payment on the order's own checkout:
     * refunds keep going to the payment the order was confirmed with. The mismatch is logged.
     *
     * @return void
     */
    public function testADifferentStoredPaymentIdIsNotOverwritten(): void
    {
        $order = $this->givenOrder(Order::STATE_COMPLETE, 'pay_this_store', 'pi_7');
        $this->expectNotConfirmedAgain($order);
        $this->payment->expects($this->never())->method('setAdditionalInformation');
        $this->orderRepository->expects($this->never())->method('save');

        $logged = [];
        $this->logger = $this->createMock(Logger::class);
        $this->logger->expects($this->atLeastOnce())->method('info')->willReturnCallback(
            static function (string $message, array $context) use (&$logged): void {
                $logged[$message] = $context;
            }
        );

        $this->processPaymentPaid('pay_other_store', 'pi_7');

        $mismatch = $logged['Webhook: order already has a different PayMongo payment ID, kept it'] ?? null;
        $this->assertSame(
            ['order_id' => '000000007', 'stored_payment_id' => 'pay_this_store', 'webhook_payment_id' => 'pay_other_store'],
            $mismatch
        );
    }

    /**
     * A payment reported for a cancelled order is logged as a warning for the merchant to
     * check, since the customer may have been charged.
     *
     * @return void
     */
    public function testPaymentForACancelledOrderIsLoggedAsAWarning(): void
    {
        $order = $this->givenOrder(Order::STATE_CANCELED, null, 'pi_7');
        $this->expectNotConfirmedAgain($order);
        $this->expectPaymentIdSaved('pay_7');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->logger = $this->createMock(Logger::class);
        $this->logger->expects($this->once())->method('warning')->with(
            'Webhook: PayMongo reports a payment for a cancelled order',
            $this->callback(static fn (array $context): bool => $context['payment_id'] === 'pay_7')
        );

        $this->processPaymentPaid('pay_7', 'pi_7');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function awaitingStates(): array
    {
        return [
            'pending payment' => [Order::STATE_PENDING_PAYMENT],
            'new' => [Order::STATE_NEW],
        ];
    }

    /**
     * An order still awaiting payment is confirmed as before (here an Authorize Only card,
     * which moves to Processing without an invoice).
     *
     * @param string $state
     * @return void
     */
    #[DataProvider('awaitingStates')]
    public function testOrderAwaitingPaymentIsConfirmed(string $state): void
    {
        $order = $this->givenOrder($state, null, 'pi_7');
        $this->expectPaymentIdSaved('pay_7');
        $this->captureMode->expects($this->once())->method('isAuthorizeOnly')->with($order)->willReturn(true);

        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $order->expects($this->once())->method('addCommentToStatusHistory');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderRepository->expects($this->once())->method('save')->with($order);
        $this->orderSender->expects($this->once())->method('send')->with($order);

        $this->processPaymentPaid('pay_7', 'pi_7');
    }

    /**
     * A payment for a cancelled order from this store's own checkout alerts the admin, and the
     * alert is saved on the order (PYM-32).
     *
     * @return void
     */
    public function testPaymentForACancelledOrderAlertsTheAdmin(): void
    {
        $order = $this->givenOrder(Order::STATE_CANCELED, 'pay_7', 'pi_7');
        $this->expectNotConfirmedAgain($order);
        $this->paidCancelledOrder = $this->createMock(PaidCancelledOrder::class);
        $this->paidCancelledOrder->expects($this->once())->method('alert')->with($order, 'pay_7')->willReturn(true);
        $this->payment->expects($this->never())->method('setAdditionalInformation');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->processPaymentPaid('pay_7', 'pi_7');
    }

    /**
     * Another store on the same PayMongo account can have an order with this number: its
     * payment, for another payment intent, raises no alert here.
     *
     * @return void
     */
    public function testAnotherStoresPaymentForACancelledOrderRaisesNoAlert(): void
    {
        $order = $this->givenOrder(Order::STATE_CANCELED, 'pay_7', 'pi_7');
        $this->expectNotConfirmedAgain($order);
        $this->paidCancelledOrder = $this->createMock(PaidCancelledOrder::class);
        $this->paidCancelledOrder->expects($this->never())->method('alert');
        $this->payment->expects($this->never())->method('setAdditionalInformation');
        $this->orderRepository->expects($this->never())->method('save');

        $this->processPaymentPaid('pay_other_store', 'pi_other_store');
    }

    /**
     * The reported gap: the customer completed a 3DS or e-wallet payment on a page opened
     * before the current one. It is this order's payment: the order is confirmed, and the
     * paid page's intent becomes the order's (for a capture or the alert).
     *
     * @return void
     */
    public function testPaymentOnAnEarlierPageConfirmsTheOrder(): void
    {
        $order = $this->givenOrder(
            Order::STATE_PENDING_PAYMENT,
            null,
            'pi_current',
            [['session' => 'cs_earlier', 'intent' => 'pi_earlier']]
        );
        $this->payment->expects($this->exactly(2))->method('setAdditionalInformation')
            ->willReturnCallback(function (string $key, $value) {
                $this->assertContains([$key, $value], [
                    ['paymongo_payment_intent_id', 'pi_earlier'],
                    ['paymongo_payment_id', 'pay_7'],
                ]);
                return $this->payment;
            });
        $this->captureMode->expects($this->once())->method('isAuthorizeOnly')->willReturn(true);
        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $this->orderRepository->expects($this->once())->method('save')->with($order);
        $this->orderSender->expects($this->once())->method('send')->with($order);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');

        $this->processPaymentPaid('pay_7', 'pi_earlier');
    }

    /**
     * When the order stays busy for the whole wait, the event is not processed: the webhook
     * throws, so it answers PayMongo with a retry and does not mark the event processed.
     *
     * @return void
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testBusyOrderAsksPayMongoToRetry(): void
    {
        $lockManager = $this->createStub(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(false);
        $controller = $this->controller($lockManager);

        $this->expectException(\PayMongo\Payment\Model\Order\OrderBusyException::class);

        (new \ReflectionMethod($controller, 'withOrderLock'))->invoke(
            $controller,
            '000000007',
            'payment.paid',
            fn () => $this->fail('Nothing may run without the lock.')
        );
    }

    /**
     * Another store's payment for its own order with this number never confirms, invoices or
     * gives a payment ID to this store's order, which is still awaiting its own payment.
     *
     * @return void
     */
    public function testAnotherStoresPaymentDoesNotConfirmAPendingOrder(): void
    {
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null, 'pi_7');
        $this->expectNotConfirmedAgain($order);
        $this->payment->expects($this->never())->method('setAdditionalInformation');
        $this->orderRepository->expects($this->never())->method('save');

        $this->processPaymentPaid('pay_other_store', 'pi_other_store');
    }

    /**
     * A declined attempt keeps the order open for a retry, with PayMongo's reason on it. It is
     * never cancelled: the customer can still pay on PayMongo's page (PYM-32).
     *
     * @return void
     */
    public function testDeclinedAttemptKeepsTheOrderOpen(): void
    {
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null, 'pi_7');
        $order->expects($this->never())->method('cancel');
        $order->expects($this->never())->method('setState');
        // Only the comment is saved: saving the order would restart the Pending Payment lifetime.
        $history = $this->createStub(\Magento\Sales\Model\Order\Status\History::class);
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn ($comment): bool => str_contains((string) $comment, 'insufficient funds')
                && str_contains((string) $comment, 'can still pay')
        ))->willReturn($history);
        $this->historyRepository = $this->createMock(OrderStatusHistoryRepositoryInterface::class);
        $this->historyRepository->expects($this->once())->method('save')->with($history);
        $this->orderRepository->expects($this->never())->method('save');
        $this->expectNoPaymentProcessing();

        $this->processPaymentFailed('pi_7', 'The card has insufficient funds to complete the purchase.');
    }

    /**
     * A declined attempt on another checkout (another store's order with this number), or on
     * an order no longer awaiting payment, changes nothing.
     *
     * @return array<string, array{string, string}>
     */
    public static function ignoredFailures(): array
    {
        return [
            'another store\'s checkout' => [Order::STATE_PENDING_PAYMENT, 'pi_other_store'],
            'already paid'             => [Order::STATE_PROCESSING, 'pi_7'],
            'already cancelled'        => [Order::STATE_CANCELED, 'pi_7'],
        ];
    }

    /**
     * @param string $state
     * @param string $eventIntentId
     * @return void
     */
    #[DataProvider('ignoredFailures')]
    public function testDeclinedAttemptIsIgnoredWhenNotThisOrdersOpenCheckout(
        string $state,
        string $eventIntentId
    ): void {
        $order = $this->givenOrder($state, null, 'pi_7');
        $order->expects($this->never())->method('cancel');
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->orderRepository->expects($this->never())->method('save');
        $this->expectNoPaymentProcessing();

        $this->processPaymentFailed($eventIntentId, 'Declined.');
    }

    /**
     * A checkout session webhook names the paid payment, not a declined attempt listed before
     * it: the order keeps the first ID it is given, and refunds go to it.
     *
     * @return void
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCheckoutSessionWebhookNamesThePaidPayment(): void
    {
        $session = ['id' => 'cs_7', 'attributes' => ['payments' => [
            ['id' => 'pay_declined', 'attributes' => ['status' => 'failed']],
            ['id' => 'pay_7', 'attributes' => ['status' => 'paid']],
        ]]];

        $this->assertSame('pay_7', $this->extractPaymentId($session, 'checkout_session.payment.paid'));
    }

    /**
     * A checkout session webhook with no paid payment names none.
     *
     * @return void
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCheckoutSessionWebhookWithoutAPaidPaymentNamesNone(): void
    {
        $session = ['id' => 'cs_7', 'attributes' => ['payments' => [
            ['id' => 'pay_declined', 'attributes' => ['status' => 'failed']],
        ]]];

        $this->assertNull($this->extractPaymentId($session, 'checkout_session.payment.paid'));
    }

    /**
     * A payment.paid webhook is about the payment itself.
     *
     * @return void
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testPaymentWebhookNamesItsOwnPayment(): void
    {
        $this->assertSame(
            'pay_7',
            $this->extractPaymentId(['id' => 'pay_7', 'attributes' => ['status' => 'paid']], 'payment.paid')
        );
    }

    /**
     * A webhook never confirms an order with no PayMongo checkout stored on it: there is nothing
     * to show the payment is this order's, and another site on the account can have an order
     * with this number.
     *
     * @return void
     */
    public function testOrderWithNoStoredCheckoutIsNotConfirmed(): void
    {
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null);
        $this->expectNotConfirmedAgain($order);
        $this->payment->expects($this->never())->method('setAdditionalInformation');
        $this->orderRepository->expects($this->never())->method('save');

        $this->processPaymentPaid('pay_other_site', 'pi_other_site');
    }

    /**
     * An event naming no payment intent or checkout session cannot be checked, so it is ignored.
     *
     * @return void
     */
    public function testEventNamingNoCheckoutIsIgnored(): void
    {
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null, 'pi_7');
        $this->expectNotConfirmedAgain($order);
        $this->payment->expects($this->never())->method('setAdditionalInformation');
        $this->orderRepository->expects($this->never())->method('save');

        $this->processPaymentPaid('pay_7');
    }

    /**
     * An order placed with another payment method (bank transfer, cash on delivery) is never
     * marked paid by a PayMongo webhook.
     *
     * @return void
     */
    public function testOrderNotPaidWithPayMongoIsIgnored(): void
    {
        $order = $this->givenOrder(Order::STATE_NEW, null, 'pi_7', [], 'checkmo');
        $this->expectNotConfirmedAgain($order);
        $this->payment->expects($this->never())->method('setAdditionalInformation');
        $this->orderRepository->expects($this->never())->method('save');

        $this->processPaymentPaid('pay_7', 'pi_7');
    }

    /**
     * Only checkout IDs already stored on the order are written to it: a session the order does
     * not know is not stored, even when the event's payment intent is the order's.
     *
     * @return void
     */
    public function testUnknownCheckoutSessionIsNotStored(): void
    {
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null, 'pi_7');
        $this->expectPaymentIdSaved('pay_7');
        $this->captureMode->expects($this->once())->method('isAuthorizeOnly')->willReturn(true);
        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $this->orderRepository->expects($this->once())->method('save')->with($order);
        $this->orderSender->expects($this->once())->method('send')->with($order);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');

        $this->processPaymentPaid('pay_7', 'pi_7', 100000, 'PHP', 'cs_unknown');
    }

    /**
     * @return array<string, array{?int, ?string}>
     */
    public static function mismatchedPayments(): array
    {
        return [
            'less than the total'  => [90000, 'PHP'],
            'more than the total'  => [110000, 'PHP'],
            'another currency'     => [100000, 'USD'],
        ];
    }

    /**
     * A payment on the order's own checkout that is not its grand total puts the order on hold
     * and alerts the admin. It is not confirmed, invoiced or emailed.
     *
     * @param int|null $amount
     * @param string|null $currency
     * @return void
     */
    #[DataProvider('mismatchedPayments')]
    public function testPaymentNotMatchingTheTotalPutsTheOrderOnHold(?int $amount, ?string $currency): void
    {
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null, 'pi_7');
        $this->expectPaymentIdSavedAndMismatchRecorded('pay_7');
        $order->expects($this->once())->method('hold');
        $order->expects($this->never())->method('setState');
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn ($comment): bool => str_contains((string) $comment, 'ACTION NEEDED')
                && str_contains((string) $comment, 'pay_7')
                && str_contains((string) $comment, 'PHP 1,000.00')
        ));
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->notifier->expects($this->once())->method('addCritical');
        $this->captureMode->expects($this->once())->method('isAuthorizeOnly')->willReturn(false);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderSender->expects($this->never())->method('send');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->processPaymentPaid('pay_7', 'pi_7', $amount, $currency);
    }

    /**
     * An Authorize Only card held for a different amount from the order total is not a payment yet.
     * The order is held as an authorised order (Processing, so removing the hold does not send it back
     * to Pending Payment), its capture is recorded as not done with the card still held, so nothing
     * captures it later, and the comment says to cancel rather than refund.
     *
     * @return void
     */
    public function testCardHoldNotMatchingTheTotalIsHeldAndNeverCaptured(): void
    {
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null, 'pi_7');
        $saved = [];
        $this->payment->expects($this->atLeastOnce())->method('setAdditionalInformation')
            ->willReturnCallback(function (string $key, $value) use (&$saved) {
                $saved[$key] = $value;
                return $this->payment;
            });
        $this->captureMode->expects($this->once())->method('isAuthorizeOnly')->willReturn(true);
        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $order->expects($this->once())->method('setStatus')->with(Order::STATE_PROCESSING);
        $order->expects($this->once())->method('hold');
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn ($comment): bool => str_contains((string) $comment, 'PayMongo authorised PHP 900.00')
                && str_contains((string) $comment, 'pi_7')
                && str_contains((string) $comment, 'remove the hold, then cancel the order to release the card')
                && !str_contains((string) $comment, 'refund')
        ));
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->notifier->expects($this->once())->method('addCritical');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderSender->expects($this->never())->method('send');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->processPaymentPaid('pay_7', 'pi_7', 90000, 'PHP');

        $this->assertSame(PaymentCapture::RESULT_NOT_CAPTURED, $saved[PaymentCapture::RESULT_KEY] ?? null);
        $this->assertSame(PaymentCapture::HELD_STATUS, $saved[PaymentCapture::STATUS_KEY] ?? null);
        $this->assertSame('pi_7:90000:PHP', $saved[PaymentVerification::MISMATCH_KEY] ?? null);
    }

    /**
     * An event that leaves the amount out does not put a paid order on hold: PayMongo is asked
     * about the order's own payment intent, and a payment of the order's total confirms it.
     *
     * @return void
     */
    public function testMissingAmountIsAskedOfPayMongo(): void
    {
        $this->client = $this->createMock(PaymongoClient::class);
        $this->client->expects($this->once())->method('retrievePaymentIntent')->with('pi_7')->willReturn(
            ['data' => ['attributes' => [
                'status' => 'succeeded', 'capture_type' => 'automatic', 'amount' => 100000, 'currency' => 'PHP',
            ]]]
        );
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null, 'pi_7');
        $this->expectPaymentIdSaved('pay_7');
        $this->captureMode->expects($this->once())->method('isAuthorizeOnly')->willReturn(true);
        $order->expects($this->never())->method('hold');
        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $this->orderRepository->expects($this->once())->method('save')->with($order);
        $this->orderSender->expects($this->once())->method('send')->with($order);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');

        $this->processPaymentPaid('pay_7', 'pi_7', null, null);
    }

    /**
     * When PayMongo, asked about an event with no amount, reports a different one, the order is held.
     *
     * @return void
     */
    public function testMissingAmountThatPayMongoReportsDifferentlyPutsTheOrderOnHold(): void
    {
        $this->client = $this->createStub(PaymongoClient::class);
        $this->client->method('retrievePaymentIntent')->willReturn(
            ['data' => ['attributes' => ['status' => 'succeeded', 'amount' => 1000, 'currency' => 'PHP']]]
        );
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null, 'pi_7');
        $this->expectPaymentIdSavedAndMismatchRecorded('pay_7');
        $order->expects($this->once())->method('hold');
        $order->expects($this->never())->method('setState');
        $this->captureMode->expects($this->once())->method('isAuthorizeOnly')->willReturn(false);
        $this->orderRepository->expects($this->once())->method('save')->with($order);
        $this->orderSender->expects($this->never())->method('send');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');

        $this->processPaymentPaid('pay_7', 'pi_7', null, null);
    }

    /**
     * When PayMongo does not confirm the payment (the attempt failed), the order is neither confirmed
     * nor held: it stays awaiting payment for the customer's return or Refresh. The payment ID from
     * the order's own checkout is still saved.
     *
     * @return void
     */
    public function testMissingAmountPayMongoDoesNotConfirmLeavesTheOrderOpen(): void
    {
        $this->client = $this->createStub(PaymongoClient::class);
        $this->client->method('retrievePaymentIntent')->willReturn(
            ['data' => ['attributes' => ['status' => 'awaiting_payment_method', 'amount' => 100000]]]
        );
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null, 'pi_7');
        $this->expectPaymentIdSaved('pay_7');
        $order->expects($this->never())->method('hold');
        $this->expectNotConfirmedAgain($order);
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->processPaymentPaid('pay_7', 'pi_7', null, null);
    }

    /**
     * When PayMongo cannot be asked about an event with no amount, nothing is saved and the event is
     * left unprocessed (the webhook answers 503), so PayMongo delivers it again.
     *
     * @return void
     */
    public function testMissingAmountWhilePayMongoIsUnreachableIsRetried(): void
    {
        $this->client = $this->createStub(PaymongoClient::class);
        $this->client->method('retrievePaymentIntent')->willThrowException(new \RuntimeException('timeout'));
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null, 'pi_7');
        $order->expects($this->never())->method('hold');
        $this->expectNotConfirmedAgain($order);
        // Set on the order in memory only: it is never saved, and the retried event sets it again.
        $this->payment->expects($this->once())->method('setAdditionalInformation')
            ->with('paymongo_payment_id', 'pay_7');
        $this->orderRepository->expects($this->never())->method('save');

        $this->expectException(\PayMongo\Payment\Model\Order\PaymongoUnavailableException::class);

        $this->processPaymentPaid('pay_7', 'pi_7', null, null);
    }

    /**
     * What PayMongo can answer, just after sending a paid event without an amount, while it is
     * still finishing the payment.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function answersNotFinishedYet(): array
    {
        return [
            'still processing'                 => [['status' => 'processing', 'amount' => 100000]],
            'still awaiting the next action'   => [['status' => 'awaiting_next_action', 'amount' => 100000]],
            'paid, without saying how much'    => [['status' => 'succeeded', 'capture_type' => 'manual']],
        ];
    }

    /**
     * An event with no amount, about a payment PayMongo is still finishing or has not yet recorded
     * an amount for, is left unprocessed (the webhook answers 503) so PayMongo delivers it again,
     * instead of being acknowledged and leaving the order waiting for the customer's return.
     *
     * @param array<string, mixed> $intent The payment intent's attributes
     * @return void
     */
    #[DataProvider('answersNotFinishedYet')]
    public function testMissingAmountWhilePayMongoIsNotFinishedIsRetried(array $intent): void
    {
        $this->client = $this->createStub(PaymongoClient::class);
        $this->client->method('retrievePaymentIntent')->willReturn(['data' => ['attributes' => $intent]]);
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null, 'pi_7');
        $order->expects($this->never())->method('hold');
        $this->expectNotConfirmedAgain($order);
        $this->payment->expects($this->once())->method('setAdditionalInformation')
            ->with('paymongo_payment_id', 'pay_7');
        $this->orderRepository->expects($this->never())->method('save');

        $this->expectException(\PayMongo\Payment\Model\Order\PaymongoUnavailableException::class);

        $this->processPaymentPaid('pay_7', 'pi_7', null, null);
    }

    /**
     * A declined attempt on an order with no PayMongo checkout stored changes nothing.
     *
     * @return void
     */
    public function testDeclinedAttemptOnAnOrderWithNoStoredCheckoutIsIgnored(): void
    {
        $order = $this->givenOrder(Order::STATE_PENDING_PAYMENT, null);
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->orderRepository->expects($this->never())->method('save');
        $this->expectNoPaymentProcessing();

        $this->processPaymentFailed('pi_other_site', 'Declined.');
    }

    /**
     * The amount a webhook reports: a payment.paid event's own, a checkout session's paid
     * payment's, or, with no paid payment (a card held under Authorize Only), the amount its
     * payment intent authorised.
     *
     * @return array<string, array{array<string, mixed>, string, array{amount: ?int, currency: ?string}}>
     */
    public static function reportedAmounts(): array
    {
        return [
            'payment.paid' => [
                ['id' => 'pay_7', 'attributes' => ['status' => 'paid', 'amount' => 100000, 'currency' => 'PHP']],
                'payment.paid',
                ['amount' => 100000, 'currency' => 'PHP'],
            ],
            'checkout session, paid payment' => [
                ['id' => 'cs_7', 'attributes' => [
                    'payments' => [
                        ['id' => 'pay_declined', 'attributes' => [
                            'status' => 'failed', 'amount' => 1, 'currency' => 'PHP',
                        ]],
                        ['id' => 'pay_7', 'attributes' => [
                            'status' => 'paid', 'amount' => 100000, 'currency' => 'PHP',
                        ]],
                    ],
                    'payment_intent' => ['id' => 'pi_7', 'attributes' => ['amount' => 5, 'currency' => 'PHP']],
                ]],
                'checkout_session.payment.paid',
                ['amount' => 100000, 'currency' => 'PHP'],
            ],
            'checkout session, card held' => [
                ['id' => 'cs_7', 'attributes' => [
                    'payments' => [],
                    'payment_intent' => ['id' => 'pi_7', 'attributes' => ['amount' => 100000, 'currency' => 'PHP']],
                ]],
                'checkout_session.payment.paid',
                ['amount' => 100000, 'currency' => 'PHP'],
            ],
            'nothing reported' => [
                ['id' => 'cs_7', 'attributes' => []],
                'checkout_session.payment.paid',
                ['amount' => null, 'currency' => null],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $eventData
     * @param string $eventType
     * @param array{amount: ?int, currency: ?string} $expected
     * @return void
     */
    #[DataProvider('reportedAmounts')]
    #[AllowMockObjectsWithoutExpectations]
    public function testWebhookReportsTheAmountTaken(array $eventData, string $eventType, array $expected): void
    {
        $controller = $this->controller();

        $this->assertSame(
            $expected,
            (new \ReflectionMethod($controller, 'extractAmountTaken'))->invoke($controller, $eventData, $eventType)
        );
    }

    /**
     * @param array<string, mixed> $eventData
     * @param string $eventType
     * @return string|null
     */
    private function extractPaymentId(array $eventData, string $eventType): ?string
    {
        $controller = $this->controller();

        return (new \ReflectionMethod($controller, 'extractPaymentId'))->invoke($controller, $eventData, $eventType);
    }

    /**
     * The order keeps its state, gets no note, invoice or email, and the capture mode is not
     * even consulted (the cancelled-order alert asks PayMongo whether a card is held).
     *
     * @param Order&MockObject $order
     * @return void
     */
    private function expectNotConfirmedAgain(Order $order): void
    {
        $order->expects($this->never())->method('setState');
        $order->expects($this->never())->method('setStatus');
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->captureMode->expects($this->never())->method('isAuthorizeOnly');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderSender->expects($this->never())->method('send');
    }

    /**
     * A declined attempt never invoices, emails or changes the order's payment data.
     *
     * @return void
     */
    private function expectNoPaymentProcessing(): void
    {
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->orderSender->expects($this->never())->method('send');
        $this->captureMode->expects($this->never())->method('isAuthorizeOnly');
        $this->payment->expects($this->never())->method('setAdditionalInformation');
    }

    /**
     * A held order saves the payment's ID, and records the mismatch so it is reported only once.
     *
     * @param string $paymentId
     * @return void
     */
    private function expectPaymentIdSavedAndMismatchRecorded(string $paymentId): void
    {
        $this->payment->expects($this->exactly(2))->method('setAdditionalInformation')
            ->willReturnCallback(function (string $key, $value) use ($paymentId) {
                $this->assertTrue(
                    ($key === 'paymongo_payment_id' && $value === $paymentId)
                    || $key === PaymentVerification::MISMATCH_KEY,
                    'Unexpected additional information: ' . $key
                );
                return $this->payment;
            });
    }

    /**
     * @param string $paymentId
     * @return void
     */
    private function expectPaymentIdSaved(string $paymentId): void
    {
        $this->payment->expects($this->once())->method('setAdditionalInformation')
            ->with('paymongo_payment_id', $paymentId);
    }

    /**
     * An order for PHP 1,000.00, paid with PayMongo unless another method is given.
     *
     * @param string $state
     * @param string|null $storedPaymentId PayMongo payment ID already on the order, if any
     * @param string|null $storedIntentId PayMongo payment intent ID on the order, if any
     * @param array<int, array<string, string>> $previousCheckouts Pages opened before the current one
     * @param string $method The order's payment method
     * @return Order&MockObject
     */
    private function givenOrder(
        string $state,
        ?string $storedPaymentId,
        ?string $storedIntentId = null,
        array $previousCheckouts = [],
        string $method = 'paymongo_card'
    ): Order {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getAdditionalInformation')->willReturnMap([
            ['paymongo_payment_id', $storedPaymentId],
            ['paymongo_payment_intent_id', $storedIntentId],
            ['paymongo_checkout_session_id', null],
            [\PayMongo\Payment\Model\Order\CheckoutStart::PREVIOUS_CHECKOUTS_KEY, $previousCheckouts],
        ]);
        $this->payment = $payment;

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(7);
        $order->method('getIncrementId')->willReturn('000000007');
        $order->method('getState')->willReturn($state);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getGrandTotal')->willReturn(1000.00);
        $order->method('getOrderCurrencyCode')->willReturn('PHP');
        $order->method('canHold')->willReturn(true);

        $collection = $this->createStub(Collection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getFirstItem')->willReturn($order);
        $this->orderCollectionFactory->method('create')->willReturn($collection);

        return $order;
    }

    /**
     * Run the handler the webhook calls once it holds the order's lock. The payment is for the
     * order's total unless another amount is given.
     *
     * @param string|null $paymentId
     * @param string|null $eventIntentId
     * @param int|null $amount In centavos
     * @param string|null $currency
     * @param string|null $eventSessionId
     * @return void
     */
    private function processPaymentPaid(
        ?string $paymentId,
        ?string $eventIntentId = null,
        ?int $amount = 100000,
        ?string $currency = 'PHP',
        ?string $eventSessionId = null
    ): void {
        $controller = $this->controller();
        (new \ReflectionMethod($controller, 'processPaymentPaid'))
            ->invoke($controller, '000000007', $paymentId, $eventIntentId, $eventSessionId, $amount, $currency);
    }

    /**
     * Run the payment.failed handler the webhook calls once it holds the order's lock.
     *
     * @param string|null $eventIntentId
     * @param string|null $reason
     * @return void
     */
    private function processPaymentFailed(?string $eventIntentId, ?string $reason): void
    {
        $controller = $this->controller();
        (new \ReflectionMethod($controller, 'processPaymentFailed'))
            ->invoke($controller, '000000007', $eventIntentId, $reason);
    }
}
