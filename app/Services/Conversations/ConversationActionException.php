<?php

namespace App\Services\Conversations;

use RuntimeException;

/** A conversation action was refused; the message is safe to show (pt-BR). */
class ConversationActionException extends RuntimeException {}
