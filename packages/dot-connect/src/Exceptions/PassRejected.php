<?php

namespace Dot\Connect\Exceptions;

/** A pass that must not be trusted. The message is for the platform's log, never for the caller. */
class PassRejected extends \RuntimeException {}
