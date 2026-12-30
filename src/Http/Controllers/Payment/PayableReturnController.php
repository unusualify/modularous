<?php

declare(strict_types=1);

namespace Unusualify\Modularous\Http\Controllers\Payment;

use Illuminate\Http\Request;
use Modules\SystemPayment\Entities\Payment;
use Unusualify\Modularous\Services\Payment\PaymentConfirmationService;
use Unusualify\Payable\Http\Controllers\PaymentController;

/**
 * Guards the public payable return URL, where the caller picks both the payment and the gateway.
 */
class PayableReturnController extends PaymentController
{
    public function __construct(protected PaymentConfirmationService $confirmation) {}

    public function response(Request $request)
    {
        $payment = Payment::find($request->input('payment_id'));

        abort_if(! $payment, 404);

        // Otherwise a payment could be completed through the handler of another gateway.
        abort_if($payment->payment_gateway !== $request->input('payment_service'), 403);

        // Embedded gateways (Revolut) never return here; their handler would overwrite the stored order.
        abort_if($payment->serviceClass::hasBuiltInForm(), 404);

        // A finished payment must not be changed by replaying the return request.
        if (! $this->confirmation->isOpen($payment)) {
            return redirect()->route('admin.dashboard');
        }

        return parent::response($request);
    }
}
