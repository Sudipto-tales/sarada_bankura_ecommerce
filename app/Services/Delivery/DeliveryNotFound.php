<?php

namespace App\Services\Delivery;

/** The order isn't on this delivery boy's list (or he isn't its lead): the controller answers 404. */
final class DeliveryNotFound extends \RuntimeException
{
}
