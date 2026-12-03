<?php

declare(strict_types=1);

namespace Unusualify\Modularous\Tests\Hydrates;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\SystemPayment\Entities\PaymentCurrency;
use Modules\SystemPayment\Entities\PaymentService;
use Unusualify\Modularous\Hydrates\Inputs\PaymentServiceHydrate;
use Unusualify\Modularous\Tests\ModelTestCase;

/**
 * Covers the published filtering of the currencies sent to the PaymentService input:
 * an unpublished credit card (internal) service must not be exposed as `payment_service`,
 * and currencies that end up with no published service must not be listed at all.
 */
class PaymentServiceHydratePublishedTest extends ModelTestCase
{
    use RefreshDatabase;

    private PaymentServiceHydrate $hydrate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPaymentTables();

        $this->hydrate = new PaymentServiceHydrate(
            ['type' => 'payment-service', 'name' => 'payment'],
            null,
            null,
            true
        );
    }

    public function test_published_credit_card_service_is_exposed_for_its_currency(): void
    {
        $currency = $this->createCurrency('TRY');
        $card = $this->createService('card-test', ['is_internal' => true, 'published' => true]);
        $currency->update(['payment_service_id' => $card->id]);

        $payload = $this->payloadFor($currency);

        $this->assertNotNull($payload);
        $this->assertSame($card->id, $payload['payment_service']['id']);
        $this->assertTrue($payload['has_credit_card_payment_service']);
    }

    public function test_unpublished_credit_card_is_not_exposed_when_currency_has_published_external_service(): void
    {
        $currency = $this->createCurrency('TRY');
        $external = $this->createService('external-test', ['is_external' => true, 'published' => true]);
        $card = $this->createService('card-test', ['is_internal' => true, 'published' => false]);

        $currency->paymentServices()->attach($external->id);
        $currency->update(['payment_service_id' => $card->id]);

        $payload = $this->payloadFor($currency);

        $this->assertNotNull($payload, 'Currency with a published external service should still be listed.');
        $this->assertNull($payload['payment_service']);
        $this->assertFalse($payload['has_credit_card_payment_service']);
        $this->assertSame([$external->id], array_column($payload['payment_services'], 'id'));
    }

    public function test_unpublished_external_service_is_not_exposed(): void
    {
        $currency = $this->createCurrency('TRY');
        $published = $this->createService('external-published', ['is_external' => true, 'published' => true]);
        $unpublished = $this->createService('external-unpublished', ['is_external' => true, 'published' => false]);

        $currency->paymentServices()->attach([$published->id, $unpublished->id]);

        $payload = $this->payloadFor($currency);

        $this->assertNotNull($payload);
        $this->assertSame([$published->id], array_column($payload['payment_services'], 'id'));
    }

    public function test_currency_with_only_unpublished_credit_card_is_not_listed(): void
    {
        $currency = $this->createCurrency('EUR');
        $card = $this->createService('card-test', ['is_internal' => true, 'published' => false]);
        $currency->update(['payment_service_id' => $card->id]);

        $this->assertNull($this->payloadFor($currency));
    }

    /**
     * Serialized payload of the given currency as the PaymentService input receives it,
     * or null when the currency is not listed.
     */
    private function payloadFor(PaymentCurrency $currency): ?array
    {
        $method = new \ReflectionMethod($this->hydrate, 'getSupportedCurrencies');

        $item = $method->invoke($this->hydrate, false)->firstWhere('id', $currency->id);

        return $item?->toArray();
    }

    private function createCurrency(string $iso): PaymentCurrency
    {
        return PaymentCurrency::query()->create([
            'name' => $iso,
            'symbol' => $iso,
            'iso_4217' => $iso,
            'iso_4217_number' => $iso === 'TRY' ? 949 : 978,
        ]);
    }

    private function createService(string $key, array $attributes = []): PaymentService
    {
        return PaymentService::query()->create(array_merge([
            'name' => $key,
            'key' => $key,
            'transaction_fee_percentage' => 0,
            'is_external' => false,
            'is_internal' => false,
            'published' => true,
        ], $attributes));
    }

    private function createPaymentTables(): void
    {
        $currencyTable = config('priceable.tables.currencies', 'unfy_currencies');

        if (! Schema::hasTable('payment_services')) {
            Schema::create('payment_services', function (Blueprint $table) {
                createDefaultTableFields($table);
                $table->string('name')->unique();
                $table->string('key')->unique();
                $table->decimal('transaction_fee_percentage', 5, 2)->default(0.00);
                $table->boolean('is_external')->default(false);
                $table->boolean('is_internal')->default(false);
                $table->string('button_style')->nullable();
                createDefaultExtraTableFields($table);
            });
        }

        if (! Schema::hasTable('payment_currency_payment_service')) {
            Schema::create('payment_currency_payment_service', function (Blueprint $table) use ($currencyTable) {
                createDefaultRelationshipTableFields($table, 'payment_currency', 'payment_service', $currencyTable);
            });
        }

        if (! Schema::hasColumn($currencyTable, 'payment_service_id')) {
            Schema::table($currencyTable, function (Blueprint $table) {
                $table->unsignedBigInteger('payment_service_id')->nullable();
            });
        }
    }
}
