<?php

namespace App\Services\Outbound;

use RuntimeException;

/** A message could not be queued; the message is safe to show to the agent (pt-BR). */
class OutboundMessageException extends RuntimeException {}
