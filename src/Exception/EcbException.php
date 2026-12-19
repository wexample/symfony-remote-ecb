<?php

namespace Wexample\SymfonyRemoteEcb\Exception;

use Throwable;
use Wexample\PhpRemote\Exception\RemoteException;
use Wexample\SymfonyRemoteEcb\Service\EcbExchangeRateProvider;

/**
 * The ECB feed could not be read: unreachable, or not the XML it publishes.
 * A currency or a day it has no rate for is no failure: the provider answers null.
 */
class EcbException extends RemoteException
{
    public function __construct(
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct(EcbExchangeRateProvider::KEY, $message, $previous);
    }
}
