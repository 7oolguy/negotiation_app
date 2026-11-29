<?php

namespace App\Http\Controllers;

use App\Models\PaymentCharge;
use App\Services\AuditLogger;
use Illuminate\Http\Response;

/**
 * Public payer page. The opaque token identifies one charge; the page shows
 * only its payment instructions and the beneficiary. No student, debt or
 * guardian data is rendered.
 */
class PayerPaymentController extends Controller
{
    public function __invoke(string $token): Response
    {
        abort_unless(strlen($token) === 48, 404);

        $charge = PaymentCharge::with('account:id,beneficiary_name')
            ->where('public_token', $token)
            ->firstOrFail();

        AuditLogger::log(event: 'payer_page_viewed', auditable: $charge);

        return response()
            ->view('payments.pay', [
                'charge' => $charge,
                'beneficiary' => $charge->account->beneficiary_name,
                'amount' => 'R$ '.number_format($charge->amount_cents / 100, 2, ',', '.'),
                'payable' => $charge->status === PaymentCharge::STATUS_CREATED
                    && ($charge->expires_at === null || $charge->expires_at->isFuture()),
            ])
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
