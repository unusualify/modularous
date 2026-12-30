<?php

namespace Modules\SystemPayment\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Modules\SystemNotification\Events\PaymentCompleted;
use Modules\SystemNotification\Events\PaymentFailed;
use Modules\SystemPayment\Entities\Payment;
use Modules\SystemPayment\Entities\PaymentCurrency;
use Modules\SystemPayment\Entities\PaymentService;
use Modules\SystemPricing\Entities\Currency;
use Modules\SystemPricing\Entities\Price;
use Unusualify\Modularous\Entities\Enums\PaymentStatus;
use Unusualify\Modularous\Facades\CurrencyExchange;
use Unusualify\Modularous\Facades\Filepond;
use Unusualify\Modularous\Facades\Modularous;
use Unusualify\Modularous\Services\MessageStage;
use Unusualify\Modularous\Services\Payment\PaymentConfirmationService;
use Unusualify\Modularous\Services\Payment\RevolutOrderVerifier;
use Unusualify\Payable\Payable;

class PriceController extends Controller
{
    protected $currencyService;

    public function pay(Request $request)
    {
        $priceTable = (new Price)->getTable();
        $request->validate([
            'price_id' => 'required|exists:' . $priceTable . ',id',
        ]);

        $params = $request->all();
        $price = Price::with('currency', 'vatRate')->find($params['price_id']);

        $previousUrl = url()->previous();

        if ($price->payment && $price->payment->status == PaymentStatus::COMPLETED) {
            $modalService = modularous_modal_service('warning', 'mdi-alert-circle-outline', __('Paid Before'), __('This price has already been paid! Please check the payment status.'), [
                'noCancelButton' => true,
            ]);

            if ($request->ajax()) {
                return response()->json([
                    'status' => MessageStage::ERROR,
                    'message' => 'Payment already completed',
                    'redirector' => merge_url_query($previousUrl ?? route('admin.dashboard'), [
                        'modalService' => $modalService,
                    ]),
                ], 403);
            }

            return redirect(merge_url_query($previousUrl ?? route('admin.dashboard'), [
                'modalService' => $modalService,
            ]));
        }

        $user = Auth::user();
        $company = $user->company;

        $requestCurrencyIso4217 = null;
        $paymentService = null;

        $isTransfer = false;

        if (isset($params['payment_service_id'])) {
            $paymentService = PaymentService::isTransfer()->find($params['payment_service_id']);

            if (! $paymentService) {
                return response()->json([
                    'status' => MessageStage::ERROR,
                    'message' => 'Payment service is not transferable',
                ], 403);
            }

            $isTransfer = true;
            $request->validate([
                'bank_receipt' => function ($attribute, $value, $fail) {
                    if (! $value) {
                        $fail('The bank receipt is required.');
                    }

                    if (! is_array($value)) {
                        $fail('The bank receipt must be an array.');
                    }

                    if (count($value) == 0) {
                        $fail('There must be at least one file.');
                    }

                },
                'tos' => 'required|in:true,1',
            ]);

            if (isset($params['currency_id'])) {
                $requestCurrencyIso4217 = PaymentCurrency::find($params['currency_id'])->iso_4217;
            }

        } elseif (! isset($params['payment_service'])) {
            if ($request->ajax()) {
                return response()->json([
                    'status' => MessageStage::ERROR,
                    'message' => 'Not compatible payment service',
                ], 403);
            }

            return redirect()->back()->with('error', 'Not compatible payment service');
        } else {
            $requestCurrencyIso4217 = $params['payment_service']['currency']['iso_4217'];
        }

        $useCountryBasedVatRates = Modularous::shouldUseCountryBasedVatRates();

        $rawAmount = $price->discounted_raw_amount;
        $totalAmount = $price->total_amount;

        $vatRateFrom = 'default';
        $isCompanyBasedVatRate = false;
        $companyType = $company->company_type ?? 'system';
        $companyBasedTotalAmount = $totalAmount;
        $companyBasedVatRateId = null;
        $companyBasedVatRateName = null;
        $companyBasedVatRate = null;
        $companyBasedVatRateMultiplier = null;

        $paymentCurrency = $price->paymentCurrency;
        $currency = $price->currency;
        $isPriceCurrency = true;

        if ($useCountryBasedVatRates) {

            if (Str::upper($paymentCurrency->iso_4217) != Str::upper($requestCurrencyIso4217)) {
                $paymentCurrency = PaymentCurrency::where('iso_4217', $requestCurrencyIso4217)->first();
                $currency = $paymentCurrency;
                $isPriceCurrency = false;
            }

            if ($paymentCurrency->hasCompanyVatRate()) {
                $paymentCurrency->setCompanyVatRate();
                $companyVatRate = $paymentCurrency->companyVatRate;
                if ($companyVatRate) {
                    $vatRateFrom = $paymentCurrency->isUserCorporateVatRate() ? 'country' : 'currency';
                    $totalAmount = $price->calculateTotalAmount($price->discounted_raw_amount, $companyVatRate->vat_multiplier);

                    $isCompanyBasedVatRate = true;
                    $companyBasedTotalAmount = $totalAmount;
                    $companyBasedVatRateId = $companyVatRate->id;
                    $companyBasedVatRateName = $companyVatRate->name;
                    $companyBasedVatRate = $companyVatRate->rate;
                    $companyBasedVatRateMultiplier = $companyVatRate->vat_multiplier;
                }

            }
        } elseif (Str::upper($currency->iso_4217) != Str::upper($requestCurrencyIso4217)) {
            $currency = Currency::where('iso_4217', $requestCurrencyIso4217)->first();
            $isPriceCurrency = false;
        }

        $converted = false;
        $exchangeRate = null;

        if (! $isPriceCurrency) {
            $converted = true;
            $currency = Currency::where('iso_4217', $requestCurrencyIso4217)->first();

            $rawAmount = CurrencyExchange::convertTo(
                $rawAmount,
                mb_strtoupper($requestCurrencyIso4217),
                decimals: 0,
                round: 'round'
            );
            $exchangeRate = CurrencyExchange::getExchangeRate(mb_strtoupper($requestCurrencyIso4217));

            if ($isCompanyBasedVatRate) {
                $totalAmount = intval($rawAmount * (1 + $companyBasedVatRateMultiplier));
            } else {
                $totalAmount = intval($rawAmount * (1 + $price->vat_multiplier));
            }
        }

        $orderId = uniqid('ORD');
        $modularousPayload = [
            'locale' => app()->getLocale(),
            'previous_url' => url()->previous(),
            'datetime' => now()->format('Y-m-d H:i:s'),
            'original_amount' => $price->raw_amount,
            'original_raw_amount' => $price->discounted_raw_amount,
            'discount_percentage' => $price->discount_percentage,
            'discount_amount' => $price->raw_amount - $price->discounted_raw_amount,
            'subtotal' => $price->discounted_raw_amount,
            'original_total_amount' => $price->total_amount,

            'vat_rate_id' => $price->vat_rate_id,
            'vat_rate_name' => $price->vatRate->name,
            'vat_percentage' => $price->vat_percentage,
            'vat_multiplier' => $price->vat_multiplier,

            'using_country_based_vat_rates' => $useCountryBasedVatRates,
            'vat_rate_from' => $vatRateFrom,
            'company_type' => $companyType,
            'is_company_based_vat_rate' => $isCompanyBasedVatRate,
            'company_based_vat_rate_id' => $companyBasedVatRateId,
            'company_based_vat_rate_name' => $companyBasedVatRateName,
            'company_based_vat_percentage' => $companyBasedVatRate,
            'company_based_vat_multiplier' => $companyBasedVatRateMultiplier,
            'company_based_total_amount' => $companyBasedTotalAmount,

            'converted' => $converted,
            'converted_raw_amount' => $rawAmount,
            'converted_total_amount' => $totalAmount,
            'original_currency_id' => $price->currency_id,
            'original_currency' => $price->currency->iso_4217,
            'converted_currency_id' => $currency->id,
            'converted_currency' => $currency->iso_4217,
            'exchange_rate' => $exchangeRate,
        ];

        if (! $isTransfer) {
            if (isset($params['payment_service']) && $params['payment_service']['payment_method'] == -1) {
                $paymentCurrency = PaymentCurrency::find($currency->id);
                $paymentService = $paymentCurrency->paymentService;

                if (! $paymentService) {
                    throw new \Exception('Payment service not found for currency ' . $paymentCurrency->iso_4217);
                }
            } elseif (isset($params['payment_service'])) {
                $paymentService = PaymentService::find($params['payment_service']['payment_method']);
            }
        } else {
            // get the url host
            $modularousPayload['previous_url'] = $request->header('referer');

            $paymentPayload = [
                'amount' => $totalAmount,
                'currency' => $currency->iso_4217,
                'currency_id' => $currency->id,
                'email' => $user->email,
                'order_id' => $orderId,
                'installment' => $params['installment'] ?? 1,
                'status' => PaymentStatus::PROVISION,
                'payment_gateway' => $paymentService->key,
                'payment_service_id' => $paymentService->id,
                'parameters' => [
                    'modularous' => $modularousPayload,
                ],
                'response' => [],
            ];

            $color = 'success';
            $icon = 'mdi-check-decagram-outline';
            $title = __('payment.success-title');
            $description = __('payment.transfer-description');
            $modalProps = [
                'noCancelButton' => true,
                'confirmText' => __('Continue'),
            ];

            $payment = $price->updateOrNewPayment($paymentPayload);

            Filepond::saveFile($payment, $request->bank_receipt, 'receipts');

            PaymentCompleted::dispatch($payment);

            if ($request->ajax()) {
                return response()->json([
                    'status' => MessageStage::SUCCESS,
                    'message' => 'Payment created',
                    'redirector' => merge_url_query($modularousPayload['previous_url'] ?? route('admin.dashboard'), [
                        'modalService' => modularous_modal_service($color, $icon, $title, $description, $modalProps),
                    ]),
                    // 'payment' => $payment,
                ]);
            }

            return redirect(merge_url_query($modularousPayload['previous_url'] ?? route('admin.dashboard'), [
                'modalService' => modularous_modal_service($color, $icon, $title, $description, $modalProps),
            ]));
        }

        $hasTransactionFee = Modularous::shouldIncludeTransactionFee() && $paymentService->has_transaction_fee;
        $transactionFeePercentage = 0.0;
        $transactionFeeAmount = 0.0;
        $totalAmountWithoutTransactionFee = $totalAmount;
        if ($hasTransactionFee) {
            $transactionFeePercentage = $paymentService->transaction_fee_percentage;
            $transactionFeeMultiplier = $transactionFeePercentage / 100;
            $transactionFeeAmount = round($totalAmount * $transactionFeeMultiplier, 0);
            $totalAmount = $totalAmount + $transactionFeeAmount;

        }

        $modularousPayload['total_amount_without_transaction_fee'] = $totalAmountWithoutTransactionFee;
        $modularousPayload['transaction_fee_exists'] = $hasTransactionFee;
        $modularousPayload['transaction_fee_percentage'] = $transactionFeePercentage;
        $modularousPayload['transaction_fee_amount'] = $transactionFeeAmount;
        $modularousPayload['total_amount_with_transaction_fee'] = $totalAmount;

        $payable = new Payable($paymentService->key);
        Session::put('payable_payment_service', $paymentService->key);

        $payload = [
            'amount' => $totalAmount,
            'currency' => $currency->iso_4217,
            'order_id' => $orderId,
            'installment' => $request->get('installment') ?? '1',

            'payment_group' => 'PRODUCT',
            'locale' => app()->getLocale(),

            'card_name' => $params['payment_service']['credit_card']['card_name'],
            'card_no' => str_replace(' ', '', $params['payment_service']['credit_card']['card_number']),
            'card_month' => (string) $params['payment_service']['credit_card']['card_month'],
            'card_year' => (string) $params['payment_service']['credit_card']['card_year'],
            'card_cvv' => $params['payment_service']['credit_card']['card_cvv'],

            'user_id' => $user->id,
            'user_name' => $user->name,
            'user_surname' => $user->surname,
            'user_gsm' => $user->phone,
            'user_email' => $user->email,
            'user_ip' => $request->ip(),
            'user_last_login_date' => Carbon::now()->format('Y-m-d H:i:s'),
            'user_registration_date' => $user->created_at->format('Y-m-d H:i:s'),

            'company_name' => $company ? $company->name : null,
            'user_address' => $company ? $company->address : null,
            'user_city' => $company ? $company->city : null,
            'user_country' => $company ? ($company->country ? $company->country->name : null) : null,
            'user_zip_code' => $company ? $company->zip_code : null,

            'basket_id' => uniqid(),
            'items' => [
                [
                    'id' => '1',
                    'name' => 'test',
                    'category1' => 'testcat1',
                    'category2' => 'testcat2',
                    'price' => $price->price_excluding_vat,
                    'type' => 'VIRTUAL',
                ],
            ],

            'modularous' => $modularousPayload,
        ];

        $paymentPayload = [
            'price_id' => $price->id,
            'payment_service_id' => $paymentService->id,
            'currency_id' => $currency->id,
        ];

        if ($price->payment && in_array($price->payment->status, [PaymentStatus::PENDING, PaymentStatus::FAILED])) {
            $paymentPayload['id'] = $price->payment->id;
        }

        $resp = $payable->pay($payload, paymentPayload: $paymentPayload);

        return $resp;
    }

    public function checkout(Request $request)
    {
        $priceTable = (new Price)->getTable();
        $request->validate([
            'price_id' => 'required|exists:' . $priceTable . ',id',
        ]);

        $params = $request->all();
        $price = Price::with('currency', 'vatRate')->find($params['price_id']);

        $previousUrl = url()->previous();

        if ($price->payment && $price->payment->status == PaymentStatus::COMPLETED) {
            $modalService = modularous_modal_service('warning', 'mdi-alert-circle-outline', __('Paid Before'), __('This price has already been paid! Please check the payment status.'), [
                'noCancelButton' => true,
            ]);

            if ($request->ajax()) {
                return response()->json([
                    'status' => MessageStage::ERROR,
                    'message' => 'Payment already completed',
                    'redirector' => merge_url_query($previousUrl ?? route('admin.dashboard'), [
                        'modalService' => $modalService,
                    ]),
                ], 403);
            }

            return redirect(merge_url_query($previousUrl ?? route('admin.dashboard'), [
                'modalService' => $modalService,
            ]));
        }

        $user = Auth::user();
        $company = $user->company;

        $requestCurrencyIso4217 = null;
        $paymentService = null;

        if (! isset($params['payment_service'])) {
            if ($request->ajax()) {
                return response()->json([
                    'status' => MessageStage::ERROR,
                    'message' => 'Not compatible payment service',
                ], 403);
            }

            return redirect()->back()->with('error', 'Not compatible payment service');
        } else {
            $requestCurrencyIso4217 = $params['payment_service']['currency']['iso_4217'];
        }

        $useCountryBasedVatRates = Modularous::shouldUseCountryBasedVatRates();

        $rawAmount = $price->discounted_raw_amount;
        $totalAmount = $price->total_amount;

        $vatRateFrom = 'default';
        $isCompanyBasedVatRate = false;
        $companyType = $company->company_type ?? 'system';
        $companyBasedTotalAmount = $totalAmount;
        $companyBasedVatRateId = null;
        $companyBasedVatRateName = null;
        $companyBasedVatRate = null;
        $companyBasedVatRateMultiplier = null;

        $paymentCurrency = $price->paymentCurrency;
        $currency = $price->currency;
        $isPriceCurrency = true;

        if ($useCountryBasedVatRates && $companyType !== 'system') {

            if (Str::upper($paymentCurrency->iso_4217) != Str::upper($requestCurrencyIso4217)) {
                $paymentCurrency = PaymentCurrency::where('iso_4217', $requestCurrencyIso4217)->first();
                $currency = $paymentCurrency;
                $isPriceCurrency = false;
            }

            if ($paymentCurrency->hasCompanyVatRate()) {
                $paymentCurrency->setCompanyVatRate();
                $companyVatRate = $paymentCurrency->companyVatRate;
                if ($companyVatRate) {
                    $vatRateFrom = $paymentCurrency->isUserCorporateVatRate() ? 'country' : 'currency';
                    $totalAmount = $price->calculateTotalAmount($price->discounted_raw_amount, $companyVatRate->vat_multiplier);

                    $isCompanyBasedVatRate = true;
                    $companyBasedTotalAmount = $totalAmount;
                    $companyBasedVatRateId = $companyVatRate->id;
                    $companyBasedVatRateName = $companyVatRate->name;
                    $companyBasedVatRate = $companyVatRate->rate;
                    $companyBasedVatRateMultiplier = $companyVatRate->vat_multiplier;
                }

            }
        } elseif (Str::upper($currency->iso_4217) != Str::upper($requestCurrencyIso4217)) {
            $currency = Currency::where('iso_4217', $requestCurrencyIso4217)->first();
            $isPriceCurrency = false;
        }

        $converted = false;
        $exchangeRate = null;

        if (! $isPriceCurrency) {
            $converted = true;
            $currency = Currency::where('iso_4217', $requestCurrencyIso4217)->first();

            $rawAmount = CurrencyExchange::convertTo(
                $rawAmount,
                mb_strtoupper($requestCurrencyIso4217),
                decimals: 0,
                round: 'round'
            );
            $exchangeRate = CurrencyExchange::getExchangeRate(mb_strtoupper($requestCurrencyIso4217));

            if ($isCompanyBasedVatRate) {
                $totalAmount = intval($rawAmount * (1 + $companyBasedVatRateMultiplier));
            } else {
                $totalAmount = intval($rawAmount * (1 + $price->vat_multiplier));
            }
        }

        if (isset($params['payment_service']) && $params['payment_service']['payment_method'] == -1) {
            $paymentCurrency = PaymentCurrency::find($currency->id);
            $paymentService = $paymentCurrency->paymentService;

            if (! $paymentService) {
                throw new \Exception('Payment service not found for currency ' . $paymentCurrency->iso_4217);
            }
        } elseif (isset($params['payment_service'])) {
            $paymentService = PaymentService::find($params['payment_service']['payment_method']);
        }

        if (! $paymentService->serviceClass::hasBuiltInForm()) {
            if ($request->ajax()) {
                return response()->json([
                    'status' => MessageStage::ERROR,
                    'message' => 'Payment service does not support built-in form',
                ], 403);
            }

            return redirect()->back()->with('error', 'Payment service does not support built-in form');
        }

        $orderId = uniqid('ORD');
        $modularousPayload = [
            'locale' => app()->getLocale(),
            'previous_url' => url()->previous(),
            'datetime' => now()->format('Y-m-d H:i:s'),
            'original_amount' => $price->raw_amount,
            'original_raw_amount' => $price->discounted_raw_amount,
            'discount_percentage' => $price->discount_percentage,
            'discount_amount' => $price->raw_amount - $price->discounted_raw_amount,
            'subtotal' => $price->discounted_raw_amount,
            'original_total_amount' => $price->total_amount,

            'vat_rate_id' => $price->vat_rate_id,
            'vat_rate_name' => $price->vatRate->name,
            'vat_percentage' => $price->vat_percentage,
            'vat_multiplier' => $price->vat_multiplier,

            'using_country_based_vat_rates' => $useCountryBasedVatRates,
            'vat_rate_from' => $vatRateFrom,
            'company_type' => $companyType,
            'is_company_based_vat_rate' => $isCompanyBasedVatRate,
            'company_based_vat_rate_id' => $companyBasedVatRateId,
            'company_based_vat_rate_name' => $companyBasedVatRateName,
            'company_based_vat_percentage' => $companyBasedVatRate,
            'company_based_vat_multiplier' => $companyBasedVatRateMultiplier,
            'company_based_total_amount' => $companyBasedTotalAmount,

            'converted' => $converted,
            'converted_raw_amount' => $rawAmount,
            'converted_total_amount' => $totalAmount,
            'original_currency_id' => $price->currency_id,
            'original_currency' => $price->currency->iso_4217,
            'converted_currency_id' => $currency->id,
            'converted_currency' => $currency->iso_4217,
            'exchange_rate' => $exchangeRate,
        ];

        $hasTransactionFee = Modularous::shouldIncludeTransactionFee() && $paymentService->has_transaction_fee;
        $transactionFeePercentage = 0.0;
        $transactionFeeAmount = 0.0;
        $totalAmountWithoutTransactionFee = $totalAmount;
        if ($hasTransactionFee) {
            $transactionFeePercentage = $paymentService->transaction_fee_percentage;
            $transactionFeeAmount = round($totalAmount * $transactionFeePercentage / 100, 0);
            $totalAmount = $totalAmount + $transactionFeeAmount;
        }

        $modularousPayload['total_amount_without_transaction_fee'] = $totalAmountWithoutTransactionFee;
        $modularousPayload['transaction_fee_exists'] = $hasTransactionFee;
        $modularousPayload['transaction_fee_percentage'] = $transactionFeePercentage;
        $modularousPayload['transaction_fee_amount'] = $transactionFeeAmount;
        $modularousPayload['total_amount_with_transaction_fee'] = $totalAmount;

        $payable = new Payable($paymentService->key);
        Session::put('payable_payment_service', $paymentService->key);

        $payload = [
            'amount' => $totalAmount,
            'currency' => $currency->iso_4217,
            'order_id' => $orderId,
            'installment' => $request->get('installment') ?? '1',

            'payment_group' => 'PRODUCT',
            'locale' => app()->getLocale(),

            'card_name' => $params['payment_service']['credit_card']['card_name'],
            'card_no' => str_replace(' ', '', $params['payment_service']['credit_card']['card_number']),
            'card_month' => (string) $params['payment_service']['credit_card']['card_month'],
            'card_year' => (string) $params['payment_service']['credit_card']['card_year'],
            'card_cvv' => $params['payment_service']['credit_card']['card_cvv'],

            'user_id' => $user->id,
            'user_name' => $user->name,
            'user_surname' => $user->surname,
            'user_gsm' => $user->phone,
            'user_email' => $user->email,
            'user_ip' => $request->ip(),
            'user_last_login_date' => Carbon::now()->format('Y-m-d H:i:s'),
            'user_registration_date' => $user->created_at->format('Y-m-d H:i:s'),

            'company_name' => $company ? $company->name : null,
            'user_address' => $company ? $company->address : null,
            'user_city' => $company ? $company->city : null,
            'user_country' => $company ? $company->country : null,
            'user_zip_code' => $company ? $company->zip_code : null,

            'basket_id' => uniqid(),
            'items' => [
                [
                    'id' => '1',
                    'name' => 'test',
                    'category1' => 'testcat1',
                    'category2' => 'testcat2',
                    'price' => $price->price_excluding_vat,
                    'type' => 'VIRTUAL',
                ],
            ],

            'modularous' => $modularousPayload,
        ];

        $paymentPayload = [
            'price_id' => $price->id,
            'payment_service_id' => $paymentService->id,
            'currency_id' => $currency->id,
        ];

        if ($price->payment && in_array($price->payment->status, [PaymentStatus::PENDING, PaymentStatus::FAILED])) {
            $paymentPayload['id'] = $price->payment->id;
        }

        if ($price->payment && $price->payment->email && $price->payment->email !== $user->email) {
            $paymentPayload['email'] = $user->email;
            $paymentPayload['custom_creator_id'] = $user->id;
        }

        $resp = $payable->checkout($payload, paymentPayload: $paymentPayload);

        if ($request->ajax()) {
            return $resp;
        }

        return $resp;
    }

    /**
     * Shows the payment result. The request only selects the payment, its status is never trusted.
     */
    public function response(Request $request, PaymentConfirmationService $confirmation)
    {
        $payment = Payment::find($request->input('id'));

        abort_if(! $payment, 404);

        $modularousPayload = $payment->parameters->modularous ?? new \stdClass;

        if (isset($modularousPayload->locale)) {
            app()->setLocale($modularousPayload->locale);
        }

        $reportedSuccess = $request->input('status') == 'success';
        $status = $confirmation->confirm($payment, attempts: $reportedSuccess ? 3 : 1);

        if ($status === PaymentStatus::COMPLETED) {
            $color = 'success';
            $title = __('payment.success-title');
            $description = __('payment.success-description');
            $icon = 'mdi-check-decagram-outline';
            $modalProps = [
                'noCancelButton' => true,
                'confirmText' => __('Continue'),
            ];
        } elseif ($reportedSuccess && $status === PaymentStatus::PENDING && $payment->payment_gateway === RevolutOrderVerifier::GATEWAY) {
            // Redirect gateways have a final result here, only Revolut can still be processing.
            $color = 'info';
            $title = __('payment.pending-title');
            $description = __('payment.pending-description');
            $icon = 'mdi-progress-clock';
            $modalProps = [
                'noCancelButton' => true,
                'confirmText' => __('Continue'),
            ];
        } else {
            $color = 'error';
            $title = __('payment.error-title');
            $description = __('payment.failed-description');
            $icon = 'mdi-alert-circle-outline';
            $modalProps = [
                'noConfirmButton' => true,
            ];

            if ($confirmation->isOpen($payment)) {
                $payment->touch();
                PaymentFailed::dispatch($payment);
            }
        }

        $redirector = merge_url_query($modularousPayload->previous_url ?? route('admin.dashboard'), [
            'modalService' => modularous_modal_service($color, $icon, $title, $description, $modalProps),
        ]);

        if ($request->ajax()) {
            return response()->json([
                'variant' => $color,
                'message' => $description,
                'timeout' => 1000,
                'redirector' => $redirector,
            ]);
        }

        return redirect($redirector);
    }

    /**
     * Revolut webhook. Only the order id is used, the order itself is read from Revolut.
     */
    public function revolutWebhook(Request $request, PaymentConfirmationService $confirmation)
    {
        $data = $request->validate([
            'order_id' => 'required|string|max:100',
        ]);

        $confirmation->confirmRevolutOrder($data['order_id']);

        return response()->noContent();
    }
}
