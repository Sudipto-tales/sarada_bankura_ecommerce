<?php

namespace App\Services\Coins;

/** A coin action that can't be done; the message is safe to show the customer. */
final class CoinException extends \RuntimeException
{
}
