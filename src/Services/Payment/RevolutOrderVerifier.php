<?php

declare(strict_types=1);

namespace Unusualify\Modularous\Services\Payment;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Modules\SystemPayment\Entities\Payment;
use Unusualify\Modularous\Entities\Enums\PaymentStatus;

/**
 * Reads orders from the Revolut Merchant API, the only trusted source for a Revolut payment status.
 */
class RevolutOrderVerifier
{
    public const GATEWAY = 'revolut';

    public function __construct(protected HttpFactory $http) {}

    /**
     * @return array<string, mixed>|null null when the order cannot be read
     */
    public function fetchOrder(string $orderId): ?array
    {
        $config = config('payable.services.revolut', []);
        $credentials = $config[$config['mode'] ?? 'sandbox'] ?? [];
        $url = mb_rtrim((string) ($credentials['api_url'] ?? ''), '/');

        if ($orderId === '' || $url === '' || empty($credentials['secret_key'])) {
            return null;
        }

        try {
            $response = $this->http
                ->withToken($credentials['secret_key'])
                ->withHeaders(['Revolut-Api-Version' => (string) ($config['api_version'] ?? '')])
                ->acceptJson()
                ->timeout(10)
                ->get($url . '/orders/' . rawurlencode($orderId));
        } catch (ConnectionException $e) {
            report($e);

            return null;
        }

        return $response->successful() && is_array($response->json()) ? $response->json() : null;
    }

    /**
     * Our own order id, which was sent to Revolut when the order was created.
     *
     * @param array<string, mixed> $order
     */
    public function reference(array $order): ?string
    {
        $reference = data_get($order, 'metadata.order_id')
            ?? data_get($order, 'merchant_order_data.reference')
            ?? data_get($order, 'merchant_order_ext_ref');

        return is_string($reference) && $reference !== '' ? $reference : null;
    }

    /**
     * Status proven by the order. Anything that does not match this payment stays PENDING.
     *
     * @param array<string, mixed> $order
     */
    public function statusFor(Payment $payment, array $order): PaymentStatus
    {
        $amount = data_get($order, 'amount') ?? data_get($order, 'order_amount.value');
        $currency = data_get($order, 'currency') ?? data_get($order, 'order_amount.currency');

        $matches = $this->reference($order) === (string) $payment->order_id
            && is_numeric($amount)
            && (int) $amount === (int) $payment->amount
            && mb_strtoupper((string) $currency) === mb_strtoupper((string) $payment->currency);

        if (! $matches) {
            return PaymentStatus::PENDING;
        }

        return match (mb_strtoupper((string) data_get($order, 'state'))) {
            'COMPLETED' => PaymentStatus::COMPLETED,
            'FAILED', 'CANCELLED' => PaymentStatus::FAILED,
            default => PaymentStatus::PENDING,
        };
    }
}
