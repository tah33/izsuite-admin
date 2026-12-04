<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A subscription's invoice that cannot be made as things are (Doc 20 Phase
 * C1) - no exchange rate for its currency on its day, say. Its message says
 * why, in the business's words: the period keeps it, and the schedule tries
 * again on its next run.
 */
class SubscriptionInvoiceRefused extends RuntimeException {}
