<?php

declare(strict_types=1);

namespace Unusualify\Modularous\Services\Payment;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Modules\SystemNotification\Events\PaymentCompleted;
use Modules\SystemPayment\Entities\Payment;
use Unusualify\Modularous\Entities\Enums\PaymentStatus;

/**
 * Decides whether a payment is paid without trusting anything sent by the browser.
 */
class PaymentConfirmationService
{
    /** Set on payment.parameters once PaymentCompleted has been dispatched. */
    protected const NOTIFIED_KEY = 'completion_notified_at';

    /** Older completed payments are never announced again, they predate NOTIFIED_KEY. */
    protected const ANNOUNCE_WINDOW_MINUTES = 60;

    public function __construct(protected RevolutOrderVerifier $revolut) {}

    /**
     * Confirm a payment with its provider and return its real status.
     *
     * Redirect gateways store their result before returning here, so their stored status is used.
     *
     * @param int $attempts how often to ask while the provider is still processing
     */
    public function confirm(Payment $payment, int $attempts = 1): PaymentStatus
    {
        if ($payment->status === PaymentStatus::COMPLETED) {
            return $this->complete($payment);
        }

        if ($payment->payment_gateway !== RevolutOrderVerifier::GATEWAY || ! $this->isOpen($payment)) {
            return $payment->status;
        }

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $order = $this->revolut->fetchOrder((string) data_get($payment->response, 'id', ''));
            $status = $order ? $this->revolut->statusFor($payment, $order) : PaymentStatus::PENDING;

            if ($status === PaymentStatus::COMPLETED) {
                return $this->complete($payment, $order);
            }

            if ($status === PaymentStatus::FAILED) {
                return $status;
            }

            if ($attempt < $attempts) {
                Sleep::for(1)->second();
            }
        }

        return PaymentStatus::PENDING;
    }

    /**
     * Confirm the payment behind a Revolut order, used by the webhook.
     */
    public function confirmRevolutOrder(string $revolutOrderId): ?PaymentStatus
    {
        $order = $this->revolut->fetchOrder($revolutOrderId);
        $reference = $order ? $this->revolut->reference($order) : null;

        if ($reference === null) {
            return null;
        }

        $payment = Payment::query()
            ->where('payment_gateway', RevolutOrderVerifier::GATEWAY)
            ->where('order_id', $reference)
            ->latest('id')
            ->first();

        if (! $payment) {
            return null;
        }

        $status = $this->revolut->statusFor($payment, $order);

        return $status === PaymentStatus::COMPLETED && ($this->isOpen($payment) || $payment->status === $status)
            ? $this->complete($payment, $order)
            : $payment->status;
    }

    public function isOpen(Payment $payment): bool
    {
        return in_array($payment->status, [
            PaymentStatus::PENDING,
            PaymentStatus::FAILED,
            PaymentStatus::CHECKOUT,
        ], true);
    }

    /**
     * Store the completion and announce it once, even if the browser and webhook arrive together.
     *
     * @param array<string, mixed>|null $order
     */
    protected function complete(Payment $payment, ?array $order = null): PaymentStatus
    {
        $announce = DB::transaction(function () use ($payment, $order) {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->getKey());

            if ($locked->status !== PaymentStatus::COMPLETED) {
                if (! $order || ! $this->isOpen($locked)) {
                    return false;
                }

                $locked->status = PaymentStatus::COMPLETED;
                $locked->response = $order;
                $locked->save();
            }

            $isRecent = $locked->paid_at?->gte(now()->subMinutes(self::ANNOUNCE_WINDOW_MINUTES)) ?? false;

            // paid_at keeps its first value, so a payment completed just now is always announced.
            if (data_get($locked->parameters, self::NOTIFIED_KEY) || (! $isRecent && ! $locked->wasChanged('status'))) {
                return false;
            }

            $locked->parameters = [
                ...(array) ($locked->parameters ?? []),
                self::NOTIFIED_KEY => now()->toIso8601String(),
            ];
            $locked->save();

            return true;
        });

        $payment->refresh();

        if ($announce) {
            PaymentCompleted::dispatch($payment);
        }

        return $payment->status;
    }
}
