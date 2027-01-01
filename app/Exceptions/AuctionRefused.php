<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An auction write refused for a reason the desk should just be told about
 * (an unknown bidder number, a lot already paid, nothing owed), not a forged
 * request. The message is already translated; the caller shows it as a
 * notification.
 */
class AuctionRefused extends RuntimeException {}
