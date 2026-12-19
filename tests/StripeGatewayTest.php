<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Voxyfy\AnadoluPay\AnadoluPay;
use Voxyfy\AnadoluPay\DTO\CapturePaymentData;
use Voxyfy\AnadoluPay\DTO\CreatePaymentData;
use Voxyfy\AnadoluPay\DTO\RefundPaymentData;
use Voxyfy\AnadoluPay\DTO\StatusResponse;
use Voxyfy\AnadoluPay\DTO\VerifyPaymentData;
use Voxyfy\AnadoluPay\Exceptions\InvalidSignatureException;
use Voxyfy\AnadoluPay\Exceptions\PaymentFailedException;
use Voxyfy\AnadoluPay\Exceptions\UnsupportedOperationException;
use Voxyfy\AnadoluPay\Gateways\Provider\StripeGateway;
use Voxyfy\AnadoluPay\Tests\Support\BankTestConfig;

const STRIPE_SECRET = 'sk_test_gizli_anahtar_12345';
const STRIPE_WEBHOOK_SECRET = 'whsec_test_gizli_imza_67890';

/**
 * Sabit yapılandırmayla Stripe sürücüsü üretir.
 *
 * @param  array<string, mixed>  $overrides
 */
function stripeGateway(array $overrides = []): StripeGateway
{
    /** @var StripeGateway $gateway */
    $gateway = BankTestConfig::make(StripeGateway::class, array_replace_recursive([
        'secret_key' => STRIPE_SECRET,
        'endpoints' => ['payment_api' => 'https://api.stripe.com'],
        'extra' => [
            'api_version' => '2024-06-20',
            'webhook_secret' => STRIPE_WEBHOOK_SECRET,
            'webhook_tolerance' => 300,
        ],
    ], $overrides));

    return $gateway;
}

/**
 * Stripe için 3d_host ödeme verisi üretir.
 */
function stripeOrder(
    float $amount = 199.90,
    string $currency = 'TRY',
    string $paymentModel = CreatePaymentData::MODEL_3D_HOST,
): CreatePaymentData {
    return new CreatePaymentData(
        amount: $amount,
        currency: $currency,
        orderId: 'ORDER-1',
        customer: ['email' => 'ahmet@example.com', 'name' => 'Ahmet Yılmaz'],
        successUrl: 'https://shop.test/basarili',
        failUrl: 'https://shop.test/iptal',
        paymentModel: $paymentModel,
    );
}

/**
 * Form kodlu istek gövdesini diziye çevirir.
 *
 * @return array<string, mixed>
 */
function stripeFormBody(Request $request): array
{
    parse_str($request->body(), $fields);

    /** @var array<string, mixed> $fields */
    return $fields;
}

/**
 * Geçerli Stripe-Signature başlığı üretir.
 */
function stripeSignatureHeader(string $rawBody, int $timestamp, string $secret = STRIPE_WEBHOOK_SECRET): string
{
    $sig = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

    return sprintf('t=%d,v1=%s', $timestamp, $sig);
}

describe('Stripe oturum oluşturma ve ön provizyon', function () {
    it('stripe preset anahtarından çözümlenir', function () {
        expect(app(AnadoluPay::class)->driver('stripe'))->toBeInstanceOf(StripeGateway::class);
    });

    it('Checkout oturumunu doğru uç, başlık ve form alanlarıyla oluşturur', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_123',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_123',
            ]),
        ]);

        $response = stripeGateway()->createPayment(stripeOrder());

        expect($response->success)->toBeTrue()
            ->and($response->paymentId)->toBe('cs_test_123')
            ->and($response->redirectUrl)->toBe('https://checkout.stripe.com/c/pay/cs_test_123');

        Http::assertSent(function (Request $request) {
            $body = stripeFormBody($request);

            return $request->method() === 'POST'
                && $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
                && $request->header('Authorization')[0] === 'Bearer '.STRIPE_SECRET
                && $request->header('Stripe-Version')[0] === '2024-06-20'
                && $request->header('Idempotency-Key')[0] === 'anadolupay-checkout-ORDER-1'
                && $body['mode'] === 'payment'
                && $body['client_reference_id'] === 'ORDER-1'
                && $body['metadata']['order_id'] === 'ORDER-1'
                && $body['success_url'] === 'https://shop.test/basarili'
                && $body['cancel_url'] === 'https://shop.test/iptal'
                && $body['line_items'][0]['price_data']['currency'] === 'try'
                && $body['line_items'][0]['price_data']['unit_amount'] === '19990'
                && $body['line_items'][0]['quantity'] === '1'
                && $body['customer_email'] === 'ahmet@example.com'
                && ! isset($body['payment_intent_data']['capture_method']);
        });
    });

    it('ön provizyonda capture_method alanını manual gönderir', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_pre_1',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_pre_1',
            ]),
        ]);

        $response = stripeGateway()->preAuthorize(stripeOrder());

        expect($response->success)->toBeTrue();

        Http::assertSent(function (Request $request) {
            $body = stripeFormBody($request);

            return $request->header('Idempotency-Key')[0] === 'anadolupay-preauth-ORDER-1'
                && ($body['payment_intent_data']['capture_method'] ?? null) === 'manual';
        });
    });

    it('desteklenmeyen ödeme modellerini UnsupportedOperationException ile reddeder', function (string $model) {
        stripeGateway()->createPayment(stripeOrder(paymentModel: $model));
    })->with([
        '3d' => CreatePaymentData::MODEL_3D_SECURE,
        '3d_pay' => CreatePaymentData::MODEL_3D_PAY,
        'regular' => CreatePaymentData::MODEL_NON_SECURE,
    ])->throws(UnsupportedOperationException::class);

    it('sıfır ondalıklı JPY tutarını tam sayıya çevirir ve küsuratı reddeder', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_jpy_1',
                'url' => 'https://checkout.stripe.com/c/pay/cs_jpy_1',
            ]),
        ]);

        stripeGateway()->createPayment(stripeOrder(amount: 500.00, currency: 'JPY'));

        Http::assertSent(function (Request $request) {
            $body = stripeFormBody($request);

            return $body['line_items'][0]['price_data']['currency'] === 'jpy'
                && $body['line_items'][0]['price_data']['unit_amount'] === '500';
        });

        expect(fn () => stripeGateway()->createPayment(stripeOrder(amount: 500.50, currency: 'JPY')))
            ->toThrow(PaymentFailedException::class);
    });

    it('üç ondalıklı KWD tutarını binde bir birimine çevirir', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_kwd_1',
                'url' => 'https://checkout.stripe.com/c/pay/cs_kwd_1',
            ]),
        ]);

        stripeGateway()->createPayment(stripeOrder(amount: 10.50, currency: 'KWD'));

        Http::assertSent(function (Request $request) {
            $body = stripeFormBody($request);

            return $body['line_items'][0]['price_data']['currency'] === 'kwd'
                && $body['line_items'][0]['price_data']['unit_amount'] === '10500';
        });
    });

    it('boş secret_key ile isteği reddeder', function () {
        stripeGateway(['secret_key' => ''])->createPayment(stripeOrder());
    })->throws(PaymentFailedException::class);

    it('card_error yanıtında PaymentFailedException atar ve mesajda secret geçirmez', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'error' => [
                    'type' => 'card_error',
                    'code' => 'card_declined',
                    'message' => 'Your card was declined.',
                ],
            ], 402),
        ]);

        try {
            stripeGateway()->createPayment(stripeOrder());
            test()->fail('PaymentFailedException bekleniyordu.');
        } catch (PaymentFailedException $exception) {
            expect($exception->getMessage())->toContain('Your card was declined.')
                ->and($exception->getMessage())->not->toContain(STRIPE_SECRET)
                ->and($exception->context['error_type'])->toBe('card_error')
                ->and($exception->context['error_code'])->toBe('card_declined');
        }
    });
});

describe('Stripe doğrulama', function () {
    it('ödenmiş ve sipariş bilgileri eşleşen oturumu kabul eder', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_test_ok' => Http::response([
                'id' => 'cs_test_ok',
                'payment_status' => 'paid',
                'status' => 'complete',
                'amount_total' => 19990,
                'currency' => 'try',
                'client_reference_id' => 'ORDER-1',
                'payment_intent' => 'pi_test_999',
            ]),
        ]);

        $result = stripeGateway()->verify(new VerifyPaymentData(
            payload: ['session_id' => 'cs_test_ok'],
            order: ['id' => 'ORDER-1', 'amount' => 199.90, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeTrue()
            ->and($result->status)->toBe('success')
            ->and($result->paymentId)->toBe('pi_test_999');
    });

    it('ödenmemiş oturumu reddeder', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_test_unpaid' => Http::response([
                'id' => 'cs_test_unpaid',
                'payment_status' => 'unpaid',
                'status' => 'open',
                'amount_total' => 19990,
                'currency' => 'try',
                'client_reference_id' => 'ORDER-1',
            ]),
        ]);

        $result = stripeGateway()->verify(new VerifyPaymentData(
            payload: ['session_id' => 'cs_test_unpaid'],
            order: ['id' => 'ORDER-1', 'amount' => 199.90, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeFalse()
            ->and($result->status)->toBe('failed');
    });

    it('tutar uyuşmazlığında oturumu reddeder', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_test_amt' => Http::response([
                'id' => 'cs_test_amt',
                'payment_status' => 'paid',
                'amount_total' => 100,
                'currency' => 'try',
                'client_reference_id' => 'ORDER-1',
                'payment_intent' => 'pi_1',
            ]),
        ]);

        $result = stripeGateway()->verify(new VerifyPaymentData(
            payload: ['session_id' => 'cs_test_amt'],
            order: ['id' => 'ORDER-1', 'amount' => 199.90, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeFalse();
    });

    it('para birimi uyuşmazlığında oturumu reddeder', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_test_cur' => Http::response([
                'id' => 'cs_test_cur',
                'payment_status' => 'paid',
                'amount_total' => 19990,
                'currency' => 'usd',
                'client_reference_id' => 'ORDER-1',
                'payment_intent' => 'pi_1',
            ]),
        ]);

        $result = stripeGateway()->verify(new VerifyPaymentData(
            payload: ['session_id' => 'cs_test_cur'],
            order: ['id' => 'ORDER-1', 'amount' => 199.90, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeFalse();
    });

    it('client_reference_id uyuşmazlığında oturumu reddeder', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_test_ref' => Http::response([
                'id' => 'cs_test_ref',
                'payment_status' => 'paid',
                'amount_total' => 19990,
                'currency' => 'try',
                'client_reference_id' => 'BASKA-SIPARIS',
                'payment_intent' => 'pi_1',
            ]),
        ]);

        $result = stripeGateway()->verify(new VerifyPaymentData(
            payload: ['session_id' => 'cs_test_ref'],
            order: ['id' => 'ORDER-1', 'amount' => 199.90, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeFalse();
    });

    it('unpaid ve complete oturumda requires_capture ile manual PaymentIntent kabul edilir ve tam iki GET atılır', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_pre_ok' => Http::response([
                'id' => 'cs_pre_ok',
                'payment_status' => 'unpaid',
                'status' => 'complete',
                'amount_total' => 19990,
                'currency' => 'try',
                'client_reference_id' => 'ORDER-1',
                'payment_intent' => 'pi_pre_ok',
            ]),
            'api.stripe.com/v1/payment_intents/pi_pre_ok' => Http::response([
                'id' => 'pi_pre_ok',
                'status' => 'requires_capture',
                'capture_method' => 'manual',
                'amount' => 19990,
                'amount_capturable' => 19990,
                'currency' => 'try',
            ]),
        ]);

        $result = stripeGateway()->verify(new VerifyPaymentData(
            payload: ['session_id' => 'cs_pre_ok'],
            order: ['id' => 'ORDER-1', 'amount' => 199.90, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeTrue()
            ->and($result->status)->toBe('success')
            ->and($result->paymentId)->toBe('pi_pre_ok');
        Http::assertSentCount(2);
    });

    it('unpaid ve complete oturumda requires_payment_method durumundaki PaymentIntent reddedilir', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_pre_fail' => Http::response([
                'id' => 'cs_pre_fail',
                'payment_status' => 'unpaid',
                'status' => 'complete',
                'amount_total' => 19990,
                'currency' => 'try',
                'client_reference_id' => 'ORDER-1',
                'payment_intent' => 'pi_pre_fail',
            ]),
            'api.stripe.com/v1/payment_intents/pi_pre_fail' => Http::response([
                'id' => 'pi_pre_fail',
                'status' => 'requires_payment_method',
                'capture_method' => 'manual',
                'amount' => 19990,
                'currency' => 'try',
            ]),
        ]);

        $result = stripeGateway()->verify(new VerifyPaymentData(
            payload: ['session_id' => 'cs_pre_fail'],
            order: ['id' => 'ORDER-1', 'amount' => 199.90, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeFalse();
    });

    it('unpaid ve requires_capture oturumunda tutar uyuşmazlığı reddedilir', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_pre_amt' => Http::response([
                'id' => 'cs_pre_amt',
                'payment_status' => 'unpaid',
                'status' => 'complete',
                'amount_total' => 100,
                'currency' => 'try',
                'client_reference_id' => 'ORDER-1',
                'payment_intent' => 'pi_pre_amt',
            ]),
            'api.stripe.com/v1/payment_intents/pi_pre_amt' => Http::response([
                'id' => 'pi_pre_amt',
                'status' => 'requires_capture',
                'capture_method' => 'manual',
                'amount' => 100,
                'amount_capturable' => 100,
                'currency' => 'try',
            ]),
        ]);

        $result = stripeGateway()->verify(new VerifyPaymentData(
            payload: ['session_id' => 'cs_pre_amt'],
            order: ['id' => 'ORDER-1', 'amount' => 199.90, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeFalse();
    });

    it('unpaid ve status open oturumu PaymentIntent sorgusu atmadan reddeder', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_pre_open' => Http::response([
                'id' => 'cs_pre_open',
                'payment_status' => 'unpaid',
                'status' => 'open',
                'amount_total' => 19990,
                'currency' => 'try',
                'client_reference_id' => 'ORDER-1',
                'payment_intent' => 'pi_pre_open',
            ]),
        ]);

        $result = stripeGateway()->verify(new VerifyPaymentData(
            payload: ['session_id' => 'cs_pre_open'],
            order: ['id' => 'ORDER-1', 'amount' => 199.90, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeFalse();
        Http::assertSentCount(1);
    });

    it('paid yolunda PaymentIntent isteği atılmaz ve tek GET yapılır', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_paid_single' => Http::response([
                'id' => 'cs_paid_single',
                'payment_status' => 'paid',
                'status' => 'complete',
                'amount_total' => 19990,
                'currency' => 'try',
                'client_reference_id' => 'ORDER-1',
                'payment_intent' => 'pi_paid_single',
            ]),
        ]);

        $result = stripeGateway()->verify(new VerifyPaymentData(
            payload: ['session_id' => 'cs_paid_single'],
            order: ['id' => 'ORDER-1', 'amount' => 199.90, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeTrue()
            ->and($result->paymentId)->toBe('pi_paid_single');
        Http::assertSentCount(1);
    });
});

describe('Stripe iade, iptal, kapama ve durum sorgusu', function () {
    it('tam iade isteğini tutar alanı olmadan gönderir', function () {
        Http::fake([
            'api.stripe.com/v1/refunds' => Http::response([
                'id' => 're_full_1',
                'status' => 'succeeded',
            ]),
        ]);

        $result = stripeGateway()->refund(new RefundPaymentData(paymentId: 'pi_123'));

        expect($result->success)->toBeTrue()
            ->and($result->refundId)->toBe('re_full_1');

        Http::assertSent(function (Request $request) {
            $body = stripeFormBody($request);

            return $request->url() === 'https://api.stripe.com/v1/refunds'
                && $request->header('Idempotency-Key')[0] === 'anadolupay-refund-pi_123-full'
                && $body['payment_intent'] === 'pi_123'
                && ! isset($body['amount']);
        });
    });

    it('kısmi iade isteğini en küçük birim tutarı ve nedeni ile gönderir', function () {
        Http::fake([
            'api.stripe.com/v1/refunds' => Http::response([
                'id' => 're_part_1',
                'status' => 'succeeded',
            ]),
        ]);

        $result = stripeGateway()->refund(new RefundPaymentData(
            paymentId: 'pi_123',
            amount: 50.00,
            currency: 'TRY',
            metadata: ['reason' => 'requested_by_customer'],
        ));

        expect($result->success)->toBeTrue()
            ->and($result->refundId)->toBe('re_part_1');

        Http::assertSent(function (Request $request) {
            $body = stripeFormBody($request);

            return $request->header('Idempotency-Key')[0] === 'anadolupay-refund-pi_123-5000'
                && $body['payment_intent'] === 'pi_123'
                && $body['amount'] === '5000'
                && $body['reason'] === 'requested_by_customer';
        });
    });

    it('yakalanmamış ödemeyi cancel ucuyla iptal eder', function () {
        Http::fake([
            'api.stripe.com/v1/payment_intents/pi_123/cancel' => Http::response([
                'id' => 'pi_123',
                'status' => 'canceled',
            ]),
        ]);

        $result = stripeGateway()->cancel(new RefundPaymentData(paymentId: 'pi_123'));

        expect($result->success)->toBeTrue()
            ->and($result->refundId)->toBe('pi_123');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.stripe.com/v1/payment_intents/pi_123/cancel'
            && $request->header('Idempotency-Key')[0] === 'anadolupay-cancel-pi_123');
    });

    it('ön provizyonu capture ucuyla kısmi tutarla kapatır', function () {
        Http::fake([
            'api.stripe.com/v1/payment_intents/pi_123/capture' => Http::response([
                'id' => 'pi_123',
                'status' => 'succeeded',
            ]),
        ]);

        $result = stripeGateway()->capture(new CapturePaymentData(
            orderId: 'pi_123',
            amount: 75.50,
            currency: 'TRY',
        ));

        expect($result->success)->toBeTrue()
            ->and($result->paymentId)->toBe('pi_123');

        Http::assertSent(function (Request $request) {
            $body = stripeFormBody($request);

            return $request->url() === 'https://api.stripe.com/v1/payment_intents/pi_123/capture'
                && $request->header('Idempotency-Key')[0] === 'anadolupay-capture-pi_123-7550'
                && $body['amount_to_capture'] === '7550';
        });
    });

    it('PaymentIntent durumlarını paket durumlarına eşler', function (string $stripeStatus, string $expected) {
        Http::fake([
            'api.stripe.com/v1/payment_intents/pi_stat' => Http::response([
                'id' => 'pi_stat',
                'status' => $stripeStatus,
                'amount' => 19990,
                'currency' => 'try',
                'metadata' => ['order_id' => 'ORDER-1'],
            ]),
        ]);

        $status = stripeGateway()->status('pi_stat');

        expect($status->found)->toBeTrue()
            ->and($status->status)->toBe($expected)
            ->and($status->orderId)->toBe('ORDER-1')
            ->and($status->amount?->minorUnits)->toBe(19990);
    })->with([
        'succeeded' => ['succeeded', StatusResponse::STATUS_PAID],
        'requires_capture' => ['requires_capture', StatusResponse::STATUS_PRE_AUTHORIZED],
        'canceled' => ['canceled', StatusResponse::STATUS_CANCELLED],
        'processing' => ['processing', StatusResponse::STATUS_PENDING],
        'requires_action' => ['requires_action', StatusResponse::STATUS_PENDING],
        'bilinmeyen' => ['something_else', StatusResponse::STATUS_UNKNOWN],
    ]);

    it('Checkout Session durumlarını paket durumlarına eşler', function () {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_stat_1' => Http::response([
                'id' => 'cs_stat_1',
                'payment_status' => 'paid',
                'status' => 'complete',
                'amount_total' => 19990,
                'currency' => 'try',
                'client_reference_id' => 'ORDER-1',
                'payment_intent' => 'pi_1',
            ]),
            'api.stripe.com/v1/checkout/sessions/cs_stat_2' => Http::response([
                'id' => 'cs_stat_2',
                'payment_status' => 'unpaid',
                'status' => 'expired',
                'client_reference_id' => 'ORDER-2',
            ]),
        ]);

        expect(stripeGateway()->status('cs_stat_1')->status)->toBe(StatusResponse::STATUS_PAID)
            ->and(stripeGateway()->status('cs_stat_2')->status)->toBe(StatusResponse::STATUS_FAILED);
    });
});

describe('Stripe webhook imza doğrulaması', function () {
    it('geçerli webhook imzasını kabul eder', function () {
        $now = 1_700_000_000;
        $rawBody = '{"id":"evt_1","type":"checkout.session.completed"}';
        $header = stripeSignatureHeader($rawBody, $now);

        stripeGateway()->verifyWebhookSignature($rawBody, $header, $now);
    })->throwsNoExceptions();

    it('bozuk webhook imzasını reddeder', function () {
        $now = 1_700_000_000;
        $rawBody = '{"id":"evt_1"}';
        $header = sprintf('t=%d,v1=%s', $now, str_repeat('a', 64));

        stripeGateway()->verifyWebhookSignature($rawBody, $header, $now);
    })->throws(InvalidSignatureException::class);

    it('300 saniyeden eski zaman damgasını reddeder', function () {
        $now = 1_700_000_000;
        $oldTimestamp = $now - 301;
        $rawBody = '{"id":"evt_old"}';
        $header = stripeSignatureHeader($rawBody, $oldTimestamp);

        stripeGateway()->verifyWebhookSignature($rawBody, $header, $now);
    })->throws(InvalidSignatureException::class);

    it('boş webhook_secret ile doğrulamayı reddeder', function () {
        $now = 1_700_000_000;
        $rawBody = '{"id":"evt_1"}';
        $header = stripeSignatureHeader($rawBody, $now, '');

        stripeGateway(['extra' => ['webhook_secret' => '']])
            ->verifyWebhookSignature($rawBody, $header, $now);
    })->throws(PaymentFailedException::class);

    it('boş ham gövde ile doğrulamayı reddeder', function () {
        $now = 1_700_000_000;
        $header = stripeSignatureHeader('', $now);

        stripeGateway()->verifyWebhookSignature('', $header, $now);
    })->throws(InvalidSignatureException::class);

    it('çoklu v1 imzası taşıyan başlıkta geçerli olanı kabul eder', function () {
        $now = 1_700_000_000;
        $rawBody = '{"id":"evt_rot"}';
        $validSig = hash_hmac('sha256', $now.'.'.$rawBody, STRIPE_WEBHOOK_SECRET);
        $header = sprintf('t=%d,v1=%s,v1=%s', $now, str_repeat('0', 64), $validSig);

        stripeGateway()->verifyWebhookSignature($rawBody, $header, $now);
    })->throwsNoExceptions();
});
