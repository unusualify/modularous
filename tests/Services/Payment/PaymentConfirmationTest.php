<?php

namespace Unusualify\Modularous\Tests\Services\Payment;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Modules\SystemNotification\Events\PaymentCompleted;
use Modules\SystemNotification\Events\PaymentFailed;
use Modules\SystemPayment\Entities\Payment;
use Modules\SystemPayment\Entities\PaymentService;
use Modules\SystemPayment\Http\Controllers\PriceController;
use Modules\SystemPricing\Entities\Price;
use Oobook\Priceable\Models\Currency;
use Oobook\Priceable\Models\PriceType;
use Oobook\Priceable\Models\VatRate;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Unusualify\Modularous\Entities\Enums\PaymentStatus;
use Unusualify\Modularous\Http\Controllers\Payment\PayableReturnController;
use Unusualify\Modularous\Services\Payment\PaymentConfirmationService;
use Unusualify\Modularous\Tests\ModelTestCase;
use Unusualify\Payable\Http\Controllers\PaymentController;

class PaymentConfirmationTest extends ModelTestCase
{
    use RefreshDatabase;

    protected Price $price;

    protected PaymentService $paymentService;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payable.services.revolut' => [
                'mode' => 'sandbox',
                'api_version' => '2024-05-01',
                'sandbox' => ['api_url' => 'https://revolut.test/api', 'secret_key' => 'secret'],
            ],
        ]);

        if (! Schema::hasTable('payment_services')) {
            Schema::create('payment_services', function (Blueprint $table) {
                createDefaultTableFields($table);
                $table->string('name')->unique();
                $table->string('key')->unique();
                $table->boolean('is_external')->default(false);
                $table->boolean('is_internal')->default(false);
                $table->string('button_style')->nullable();
                createDefaultExtraTableFields($table);
            });
        }

        $this->paymentService = PaymentService::firstOrCreate(['key' => 'revolut'], ['name' => 'Revolut']);
        $this->price = Price::create([
            'priceable_id' => 1,
            'priceable_type' => 'TestPriceable',
            'role' => 'payment',
            'raw_amount' => 10000,
            'price_including_vat' => 12000,
            'currency_id' => Currency::create(['name' => 'Euro', 'iso_4217' => 'EUR', 'symbol' => '€'])->id,
            'vat_rate_id' => VatRate::create(['name' => 'VAT', 'slug' => 'vat', 'rate' => 20.0])->id,
            'price_type_id' => PriceType::create(['name' => 'Standard'])->id,
        ]);

        Sleep::fake();
        Event::fake([PaymentCompleted::class, PaymentFailed::class]);
        Http::preventStrayRequests();
    }

    protected function payment(array $attributes = []): Payment
    {
        return Payment::create([
            'price_id' => $this->price->id,
            'payment_service_id' => $this->paymentService->id,
            'payment_gateway' => 'revolut',
            'order_id' => 'ORD1',
            'amount' => 12000,
            'currency' => 'EUR',
            'currency_id' => $this->price->currency_id,
            'status' => PaymentStatus::PENDING,
            'email' => 'test@example.com',
            'parameters' => ['modularous' => ['previous_url' => 'https://app.test/press-releases', 'locale' => 'en']],
            'response' => ['id' => 'rev-1'],
            ...$attributes,
        ]);
    }

    protected function fakeOrder(array $overrides = []): void
    {
        Http::fake(['revolut.test/api/orders/rev-1' => Http::response([
            'id' => 'rev-1',
            'state' => 'completed',
            'amount' => 12000,
            'currency' => 'EUR',
            'metadata' => ['order_id' => 'ORD1'],
            ...$overrides,
        ])]);
    }

    protected function respond(Payment $payment, string $status): array
    {
        $request = Request::create('/response', 'POST', ['id' => $payment->id, 'status' => $status]);
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        return app(PriceController::class)->response($request, app(PaymentConfirmationService::class))->getData(true);
    }

    public function test_order_completed_at_revolut_is_marked_paid_and_announced_once(): void
    {
        $this->fakeOrder();
        $payment = $this->payment();

        $this->assertSame('success', $this->respond($payment, 'success')['variant']);
        $this->respond($payment, 'success');
        app(PaymentConfirmationService::class)->confirmRevolutOrder('rev-1');

        $payment->refresh();
        $this->assertSame(PaymentStatus::COMPLETED, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame('https://app.test/press-releases', $payment->parameters->modularous->previous_url);
        Event::assertDispatchedTimes(PaymentCompleted::class, 1);
    }

    public static function unprovenOrders(): array
    {
        return [
            'not paid' => [['state' => 'pending']],
            'only authorised' => [['state' => 'authorised']],
            'other amount' => [['amount' => 100]],
            'other currency' => [['currency' => 'TRY']],
            'order of another payment' => [['metadata' => ['order_id' => 'ORD2']]],
        ];
    }

    #[DataProvider('unprovenOrders')]
    public function test_reported_success_is_not_trusted(array $order): void
    {
        $this->fakeOrder($order);
        $payment = $this->payment();

        $this->assertSame('info', $this->respond($payment, 'success')['variant']);
        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        Event::assertNothingDispatched();
    }

    public function test_unreachable_revolut_leaves_payment_pending(): void
    {
        Http::fake(['revolut.test/*' => Http::response([], 500)]);
        $payment = $this->payment();

        $this->assertSame('info', $this->respond($payment, 'success')['variant']);
        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
    }

    public function test_redirect_gateway_uses_the_status_stored_by_its_handler(): void
    {
        $open = $this->payment(['payment_gateway' => 'garanti-pos', 'status' => PaymentStatus::FAILED]);
        $paid = $this->payment(['payment_gateway' => 'garanti-pos', 'status' => PaymentStatus::COMPLETED]);

        $this->assertSame('error', $this->respond($open, 'success')['variant']);
        $this->assertSame(PaymentStatus::FAILED, $open->refresh()->status);

        $this->assertSame('success', $this->respond($paid, 'success')['variant']);
        Event::assertDispatchedTimes(PaymentCompleted::class, 1);
    }

    public function test_redirect_gateway_without_a_stored_result_is_reported_as_failed(): void
    {
        $payment = $this->payment(['payment_gateway' => 'iyzico']);

        $this->assertSame('error', $this->respond($payment, 'success')['variant']);
        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
    }

    public function test_old_completed_payment_is_not_announced_again(): void
    {
        $payment = $this->payment(['status' => PaymentStatus::COMPLETED]);
        $payment->forceFill(['paid_at' => now()->subDays(3)])->save();

        $this->respond($payment, 'success');
        $this->respond($payment, 'error');

        Event::assertNothingDispatched();
    }

    public function test_refunded_payment_cannot_be_completed_again(): void
    {
        $this->fakeOrder();
        $payment = $this->payment(['status' => PaymentStatus::REFUNDED]);

        $this->respond($payment, 'success');
        app(PaymentConfirmationService::class)->confirmRevolutOrder('rev-1');

        $this->assertSame(PaymentStatus::REFUNDED, $payment->refresh()->status);
        Event::assertNothingDispatched();
    }

    public function test_reported_error_announces_failure_for_open_payment(): void
    {
        $this->fakeOrder(['state' => 'pending']);

        $this->assertSame('error', $this->respond($this->payment(), 'error')['variant']);
        Event::assertDispatchedTimes(PaymentFailed::class, 1);
    }

    public function test_webhook_completes_payment_after_the_browser_was_closed(): void
    {
        $this->fakeOrder();
        $payment = $this->payment();

        $response = app(PriceController::class)->revolutWebhook(
            Request::create('/webhooks/revolut', 'POST', ['event' => 'ORDER_COMPLETED', 'order_id' => 'rev-1']),
            app(PaymentConfirmationService::class)
        );

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(PaymentStatus::COMPLETED, $payment->refresh()->status);
        Event::assertDispatchedTimes(PaymentCompleted::class, 1);
    }

    public function test_payable_return_rejects_another_gateway_and_embedded_gateways(): void
    {
        $controller = app(PaymentController::class);
        $this->assertInstanceOf(PayableReturnController::class, $controller);
        $payment = $this->payment();

        foreach (['garanti-pos' => 403, 'revolut' => 404] as $gateway => $code) {
            try {
                $controller->response(Request::create('/payable/return', 'POST', [
                    'payment_id' => $payment->id,
                    'payment_service' => $gateway,
                    'mdstatus' => 1,
                    'procreturncode' => '00',
                ]));
                $this->fail('Return request was accepted');
            } catch (HttpException $e) {
                $this->assertSame($code, $e->getStatusCode());
            }
        }

        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        $this->assertSame('rev-1', $payment->response->id);
    }
}
