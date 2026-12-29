<?php

declare(strict_types=1);

namespace PayMongo\Payment\Model\Order;

/**
 * PayMongo's API could not be asked something the webhook needs, so the event was not processed.
 *
 * Like OrderBusyException, the webhook answers PayMongo with a non-2xx response and does not mark
 * the event processed, so PayMongo delivers it again later instead of the payment being dropped.
 *
 * @package   PayMongo\Payment
 * @author    DevTeam <support@devteam.com>
 * @copyright Copyright (c) 2026 PayMongo Philippines, Inc.
 * @license   MIT
 */
class PaymongoUnavailableException extends \RuntimeException
{
}
