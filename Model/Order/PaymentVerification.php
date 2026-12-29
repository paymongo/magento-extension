<?php

declare(strict_types=1);

namespace PayMongo\Payment\Model\Order;

use PayMongo\Payment\Logger\Logger;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Sales\Model\Order;

/**
 * The checks a PayMongo payment must pass before an order is marked paid.
 *
 * Every path that confirms a payment uses it: the webhook, the customer's return to the success
 * page and the admin Refresh from PayMongo, so they always agree on what counts as this order's
 * payment.
 *
 * - The order was placed with a PayMongo method.
 * - The payment is for the order's own PayMongo checkout: a payment intent or checkout session
 *   stored on the order when its PayMongo page was opened (CheckoutStart). PayMongo sends every
 *   webhook to every site on the account, and two sites can have an order with the same number.
 *   An order with no stored checkout cannot be checked, so it is never confirmed by a webhook.
 * - PayMongo took the order's grand total, in the order's currency. Otherwise the order is put
 *   on hold for the admin to check, instead of being invoiced.
 *
 * Before 2.0.2 a webhook could confirm an order with no stored checkout, and nothing compared
 * the amount, so a payment made on another site could mark an unpaid order here as paid.
 *
 * @package   PayMongo\Payment
 * @author    DevTeam <support@devteam.com>
 * @copyright Copyright (c) 2026 PayMongo Philippines, Inc.
 * @license   MIT
 */
class PaymentVerification
{
    /**
     * Payment additional_information key holding the mismatched payment already reported.
     */
    public const MISMATCH_KEY = 'paymongo_amount_mismatch';

    /** @var NotifierInterface */
    private NotifierInterface $notifier;

    /** @var Logger */
    private Logger $logger;

    /**
     * @param NotifierInterface $notifier
     * @param Logger $logger
     */
    public function __construct(NotifierInterface $notifier, Logger $logger)
    {
        $this->notifier = $notifier;
        $this->logger = $logger;
    }

    /**
     * Whether the order was placed with one of this module's payment methods.
     *
     * Every method code in etc/config.xml is "paymongo" or starts with "paymongo_", the same test
     * CheckoutStart::isPaymongoOrder() and the Refresh button use.
     *
     * @param Order $order
     * @return bool
     */
    public function isPaymongoOrder(Order $order): bool
    {
        $method = (string) $order->getPayment()?->getMethod();

        return $method === 'paymongo' || str_starts_with($method, 'paymongo_');
    }

    /**
     * The checkout IDs a PayMongo event names that belong to this order, if it is this order's.
     *
     * Null when the event cannot be shown to be about this order's own checkout. The order's
     * checkouts are the current one and those opened before it (CheckoutStart::PREVIOUS_CHECKOUTS_KEY):
     * a customer can still complete a payment on an earlier page. Every ID the event names that the
     * order can be checked against must match, and at least one must. Only matching IDs are
     * returned, so a caller can never store an ID the module did not record for this order.
     *
     * @param Order $order
     * @param string|null $intentId The payment intent the event is about, if it names one
     * @param string|null $sessionId The checkout session the event is about, if it names one
     * @return array{intent: ?string, session: ?string}|null
     */
    public function matchCheckout(Order $order, ?string $intentId, ?string $sessionId): ?array
    {
        $payment = $order->getPayment();
        if ($payment === null) {
            return null;
        }

        $intents = [(string) $payment->getAdditionalInformation('paymongo_payment_intent_id')];
        $sessions = [(string) $payment->getAdditionalInformation('paymongo_checkout_session_id')];
        foreach ((array) ($payment->getAdditionalInformation(CheckoutStart::PREVIOUS_CHECKOUTS_KEY) ?? []) as $old) {
            $intents[] = (string) ($old['intent'] ?? '');
            $sessions[] = (string) ($old['session'] ?? '');
        }
        $intents = array_filter($intents);
        $sessions = array_filter($sessions);

        $checkIntent = $intentId !== null && $intentId !== '' && $intents !== [];
        $checkSession = $sessionId !== null && $sessionId !== '' && $sessions !== [];

        if (!$checkIntent && !$checkSession) {
            return null;
        }
        if ($checkIntent && !in_array($intentId, $intents, true)) {
            return null;
        }
        if ($checkSession && !in_array($sessionId, $sessions, true)) {
            return null;
        }

        return [
            'intent' => $checkIntent ? $intentId : null,
            'session' => $checkSession ? $sessionId : null,
        ];
    }

    /**
     * Whether PayMongo took exactly the order's grand total, in the order's currency.
     *
     * An amount or currency PayMongo did not report does not match.
     *
     * @param Order $order
     * @param int|null $amount Amount PayMongo took or holds, in centavos
     * @param string|null $currency Currency PayMongo reports for it
     * @return bool
     */
    public function amountMatches(Order $order, ?int $amount, ?string $currency): bool
    {
        if ($amount === null || $currency === null) {
            return false;
        }

        return strtoupper($currency) === strtoupper($this->orderCurrency($order))
            && $amount === $this->orderAmount($order);
    }

    /**
     * The order's grand total in centavos, as PayMongo states amounts.
     *
     * The order currency's total, which is what PayMongo is asked to charge. Only PHP orders can use
     * PayMongo (AbstractPaymongoMethod::isAvailable()), so it is also the base total. If other
     * currencies are ever allowed, this must follow what the checkout session charges.
     *
     * @param Order $order
     * @return int
     */
    public function orderAmount(Order $order): int
    {
        return (int) round((float) $order->getGrandTotal() * 100);
    }

    /**
     * Put an order whose payment does not match its total on hold, and alert the admin.
     *
     * For a payment PayMongo has taken. A card hold on an Authorize Only order is not a payment yet:
     * it goes through holdForAuthorisationMismatch(), whose comment tells the admin to cancel rather
     * than refund, and which keeps the hold from being captured.
     *
     * The order is not confirmed, invoiced or emailed. The admin checks the payment in the
     * PayMongo Dashboard, then either removes the hold and invoices the order, or refunds the
     * customer, removes the hold and cancels it (Magento cannot cancel an order on hold). The
     * alert is an order comment and a critical message in the admin's System Messages, since the
     * webhook has no admin session. The caller saves the order.
     *
     * Done once per payment: the webhook's two events, the customer's return and Refresh can all
     * report the same one. Once reported, the order is left as it is, so an admin who removed the
     * hold to invoice the order is not overruled by a later report of the payment they checked.
     * The payment is known by the order's payment intent, which every path has stored on the order
     * by now, whether or not it knows the payment's own ID.
     *
     * @param Order $order
     * @param int|null $amount Amount PayMongo took or holds, in centavos
     * @param string|null $currency Currency PayMongo reports for it
     * @param string|null $reference The PayMongo payment or payment intent, for the admin to look up
     * @return bool Whether the order was held and the admin alerted (false if already reported)
     */
    public function holdForMismatch(Order $order, ?int $amount, ?string $currency, ?string $reference): bool
    {
        return $this->report($order, $amount, $currency, $reference, false);
    }

    /**
     * Put an Authorize Only order on hold, without capturing it, when the card hold is not its total.
     *
     * PayMongo authorised a different amount from the order's grand total, so capturing it would charge
     * the customer the wrong amount. Nothing is captured. The admin either captures the hold in the
     * PayMongo Dashboard and invoices the order with Capture Offline, or cancels the order, which
     * releases the card. Reported once per hold, like holdForMismatch(). The caller saves the order.
     *
     * Found either when the card is captured (PaymentCapture::capture()) or already at checkout, by
     * the webhook, Success or Refresh from PayMongo. Both record the capture as not done with the card
     * still held (PaymentCapture::hasAmountMismatch()), so the shipment, Capture from PayMongo and
     * Capture Online never capture it, and the order page points at the ACTION NEEDED comment. An
     * order found at checkout is moved to Processing first, as an authorised order is: removing the
     * hold then leaves it there, instead of in Pending Payment, which Magento cancels once the
     * pending payment lifetime has passed.
     *
     * @param Order $order
     * @param int|null $amount Amount PayMongo authorised, in centavos
     * @param string|null $currency Currency PayMongo reports for it
     * @param string|null $paymentIntentId The payment intent holding the card
     * @return bool Whether the order was held and the admin alerted (false if already reported)
     */
    public function holdForAuthorisationMismatch(
        Order $order,
        ?int $amount,
        ?string $currency,
        ?string $paymentIntentId
    ): bool {
        $payment = $order->getPayment();
        $payment?->setAdditionalInformation(PaymentCapture::RESULT_KEY, PaymentCapture::RESULT_NOT_CAPTURED);
        $payment?->setAdditionalInformation(PaymentCapture::STATUS_KEY, PaymentCapture::HELD_STATUS);

        return $this->report($order, $amount, $currency, $paymentIntentId, true);
    }

    /**
     * Hold the order and alert the admin, once per payment.
     *
     * @param Order $order
     * @param int|null $amount
     * @param string|null $currency
     * @param string|null $reference
     * @param bool $authorised Whether the amount is a card hold not yet captured, rather than a payment
     * @return bool
     */
    private function report(Order $order, ?int $amount, ?string $currency, ?string $reference, bool $authorised): bool
    {
        $payment = $order->getPayment();
        $intentId = (string) $payment?->getAdditionalInformation('paymongo_payment_intent_id');
        $key = sprintf('%s:%s:%s', $intentId ?: ($reference ?: '-'), $amount ?? '-', $currency ?? '-');
        if ($payment?->getAdditionalInformation(self::MISMATCH_KEY) === $key) {
            $this->logger->info('PayMongo payment mismatch already reported, order left as it is', [
                'order_id' => $order->getIncrementId(),
                'state'    => $order->getState(),
                'payment'  => $reference,
            ]);
            return false;
        }
        $payment?->setAdditionalInformation(self::MISMATCH_KEY, $key);

        if ($authorised && in_array($order->getState(), PaymentConfirmation::AWAITING_PAYMENT_STATES, true)) {
            $order->setState(Order::STATE_PROCESSING);
            $order->setStatus(Order::STATE_PROCESSING);
        }
        if ($order->canHold()) {
            $order->hold();
        } else {
            $this->logger->warning('PayMongo payment mismatch: the order could not be put on hold', [
                'order_id' => $order->getIncrementId(),
                'state'    => $order->getState(),
            ]);
        }

        $paid = $amount === null
            ? (string) __('an amount PayMongo did not report')
            : $this->formatAmount($amount, $currency ?? (string) __('(no currency)'));
        $total = $this->formatAmount($this->orderAmount($order), $this->orderCurrency($order));
        $reference = $reference ?: (string) __('unknown');

        $this->logger->critical($authorised
            ? 'PayMongo card hold does not match the order total, not captured and order put on hold'
            : 'PayMongo payment does not match the order total, order put on hold', [
                'order_id'     => $order->getIncrementId(),
                'paid'         => $amount,
                'currency'     => $currency,
                'order_amount' => $this->orderAmount($order),
                'payment'      => $reference,
            ]);

        $order->addCommentToStatusHistory($authorised
            ? __(
                'ACTION NEEDED: PayMongo authorised %1 on the customer\'s card (%2), but the order total is %3, so '
                . 'the payment was not captured and no invoice was created. The order is on hold. If the authorised '
                . 'amount is right, capture it in the PayMongo Dashboard, then remove the hold and create the '
                . 'invoice with Capture Offline. If not, remove the hold, then cancel the order to release the card.',
                $paid,
                $reference,
                $total
            )
            : __(
                'ACTION NEEDED: PayMongo reports a payment of %1 (%2) for this order, but the order total is %3. '
                . 'The order is on hold and was not marked as paid. Check the payment in the PayMongo Dashboard. '
                . 'If it is correct, remove the hold and create the invoice. If not, refund the customer in the '
                . 'PayMongo Dashboard, then remove the hold and cancel the order.',
                $paid,
                $reference,
                $total
            ));

        $this->notifier->addCritical(
            (string) __('PayMongo payment does not match order #%1', $order->getIncrementId()),
            (string) ($authorised
                ? __(
                    'PayMongo authorised %1 (%2) for order #%3, but the order total is %4, so the payment was not '
                    . 'captured. The order is on hold. See the order comments.',
                    $paid,
                    $reference,
                    $order->getIncrementId(),
                    $total
                )
                : __(
                    'PayMongo reports a payment of %1 (%2) for order #%3, but the order total is %4. The order is on '
                    . 'hold. Check the payment in the PayMongo Dashboard. See the order comments.',
                    $paid,
                    $reference,
                    $order->getIncrementId(),
                    $total
                ))
        );

        return true;
    }

    /**
     * The currency the order was placed in, which PayMongo was asked to charge.
     *
     * @param Order $order
     * @return string
     */
    private function orderCurrency(Order $order): string
    {
        return (string) ($order->getOrderCurrencyCode() ?: $order->getBaseCurrencyCode());
    }

    /**
     * An amount as the admin reads it.
     *
     * @param int $centavos
     * @param string $currency
     * @return string e.g. "PHP 1,250.00"
     */
    private function formatAmount(int $centavos, string $currency): string
    {
        return $currency . ' ' . number_format($centavos / 100, 2);
    }
}
