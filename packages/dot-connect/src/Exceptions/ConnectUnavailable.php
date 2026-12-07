<?php

namespace Dot\Connect\Exceptions;

/**
 * InfoDot could not be reached, or refused. `reason` is InfoDot's own error code when it gave one (invalid_grant,
 * invalid_scope, ...), otherwise `unreachable`. The platform decides what the person sees; nothing here is secret.
 */
class ConnectUnavailable extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : 'Dot Connect: '.$reason);
    }
}
