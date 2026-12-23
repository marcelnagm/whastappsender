<?php

namespace App\Services\Payments;

/** A provider refused or could not complete a call; the message is safe to show to the customer. */
class GatewayException extends \RuntimeException
{
}
