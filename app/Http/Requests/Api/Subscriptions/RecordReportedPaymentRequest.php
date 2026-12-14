<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Http\Requests\Api\Sales\RecordPaymentRequest;

/**
 * A payment reported through a subscription invoice's link, recorded (Doc 20
 * Phase G3a): Sales' own Record Payment - its date, account, amount, how it
 * was paid, reference, notes and withholding - as it reached the business.
 */
class RecordReportedPaymentRequest extends RecordPaymentRequest
{
}
