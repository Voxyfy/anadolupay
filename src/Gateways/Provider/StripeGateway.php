<?php

declare(strict_types=1);

namespace Voxyfy\AnadoluPay\Gateways\Provider;

use Voxyfy\AnadoluPay\Contracts\SupportsCancellation;
use Voxyfy\AnadoluPay\Contracts\SupportsPreAuthorization;
use Voxyfy\AnadoluPay\Contracts\SupportsStatusQuery;
use Voxyfy\AnadoluPay\DTO\CapturePaymentData;
use Voxyfy\AnadoluPay\DTO\CreatePaymentData;
use Voxyfy\AnadoluPay\DTO\PaymentResponse;
use Voxyfy\AnadoluPay\DTO\RefundPaymentData;
use Voxyfy\AnadoluPay\DTO\RefundResponse;
use Voxyfy\AnadoluPay\DTO\StatusResponse;
use Voxyfy\AnadoluPay\DTO\VerificationResponse;
use Voxyfy\AnadoluPay\DTO\VerifyPaymentData;
use Voxyfy\AnadoluPay\Exceptions\InvalidSignatureException;
use Voxyfy\AnadoluPay\Exceptions\PaymentFailedException;
use Voxyfy\AnadoluPay\Exceptions\UnsupportedOperationException;
use Voxyfy\AnadoluPay\Gateways\Bank\AbstractBankGateway;
use Voxyfy\AnadoluPay\Support\Money;

/**
 * Stripe Ödeme Geçidi
 *
 * Stripe Checkout Sessions ve PaymentIntents uçlarıyla çalışır.
 * Yalnızca barındırılan ödeme sayfası (3d_host) modeli desteklenir.
 * Ham kart verisiyle doğrudan ödeme bilinçli olarak kapsam dışındadır.
 *
 * Tüm API istekleri Bearer kimlik doğrulaması, form kodlu gövde ve
 * sabitlenmiş Stripe-Version başlığıyla gönderilir. Yazan istekler
 * tekrar gönderimde çift işlem oluşmaması için Idempotency-Key taşır.
 */
class StripeGateway extends AbstractBankGateway implements SupportsCancellation, SupportsPreAuthorization, SupportsStatusQuery
{
    /** Varsayılan Stripe API sürümü. */
    protected const DEFAULT_API_VERSION = '2024-06-20';

    /** Varsayılan webhook zaman damgası toleransı (saniye). */
    protected const DEFAULT_WEBHOOK_TOLERANCE = 300;

    /**
     * Stripe sıfır ondalıklı para birimleri.
     *
     * Bu birimlerde tutar doğrudan tam sayı olarak gönderilir.
     *
     * @var list<string>
     */
    protected const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
        'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    /**
     * Stripe üç ondalıklı para birimleri.
     *
     * Bu birimlerde en küçük birim binde birdir ve son basamak sıfır olmalıdır.
     *
     * @var list<string>
     */
    protected const THREE_DECIMAL_CURRENCIES = [
        'BHD', 'JOD', 'KWD', 'OMR', 'TND',
    ];

    /**
     * Stripe PaymentIntent durumlarının paket durumlarına eşlemesi.
     *
     * Ortak veri dosyasına dokunulmaması için sürücü içinde tutulur.
     *
     * @var array<string, string>
     */
    protected const PAYMENT_INTENT_STATUS_MAP = [
        'succeeded' => StatusResponse::STATUS_PAID,
        'requires_capture' => StatusResponse::STATUS_PRE_AUTHORIZED,
        'canceled' => StatusResponse::STATUS_CANCELLED,
        'processing' => StatusResponse::STATUS_PENDING,
        'requires_payment_method' => StatusResponse::STATUS_PENDING,
        'requires_confirmation' => StatusResponse::STATUS_PENDING,
        'requires_action' => StatusResponse::STATUS_PENDING,
    ];

    /**
     * Kabul edilen Stripe iade nedenleri.
     *
     * @var list<string>
     */
    protected const ALLOWED_REFUND_REASONS = [
        'duplicate',
        'fraudulent',
        'requested_by_customer',
    ];

    /**
     * Stripe Checkout oturumu oluşturur ve yönlendirme adresini döndürür.
     *
     * Yalnızca 3d_host modeli desteklenir. Ham kart verisi alan modeller
     * desteklenmediği için UnsupportedOperationException fırlatılır.
     */
    protected function performCreatePayment(CreatePaymentData $data): PaymentResponse
    {
        if ($data->paymentModel !== CreatePaymentData::MODEL_3D_HOST) {
            throw new UnsupportedOperationException(
                operation: sprintf(
                    "payment_model '%s' (Stripe yalnızca '%s' modelini destekler)",
                    $data->paymentModel,
                    CreatePaymentData::MODEL_3D_HOST,
                ),
                driver: $this->config->bank,
            );
        }

        $fields = $this->buildCheckoutFields($data);
        $prefix = $data->preAuthorization ? 'preauth' : 'checkout';
        $response = $this->post(
            path: '/v1/checkout/sessions',
            fields: $fields,
            idempotencyKey: sprintf('anadolupay-%s-%s', $prefix, $data->orderId),
        );

        $sessionId = $this->pick($response, ['id']);
        $redirectUrl = $this->pick($response, ['url']);

        if ($sessionId === null || $redirectUrl === null) {
            throw new PaymentFailedException(
                message: 'Stripe ödeme oturumu oluşturulamadı.',
                context: ['bank' => $this->config->bank, 'order_id' => $data->orderId],
            );
        }

        return new PaymentResponse(
            success: true,
            paymentId: $sessionId,
            redirectUrl: $redirectUrl,
            raw: $response,
        );
    }

    /**
     * Ödeme doğrulaması.
     *
     * İstek Stripe-Signature başlığı taşıyorsa önce ham gövde üzerinden
     * webhook imzası doğrulanır. Oturum kimliği biliniyorsa sonuç her
     * durumda Stripe sunucusundan yeniden okunarak teyit edilir.
     */
    protected function performVerify(VerifyPaymentData $data): VerificationResponse
    {
        $signatureHeader = $this->headerValue($data->headers, 'stripe-signature');

        if ($signatureHeader !== null) {
            $this->verifyWebhookSignature($data->rawBody, $signatureHeader);
        }

        $sessionId = $this->extractSessionId($data);

        if ($sessionId === null) {
            throw new PaymentFailedException(
                message: 'Stripe doğrulaması için oturum kimliği (session_id) bulunamadı.',
                context: ['bank' => $this->config->bank],
            );
        }

        $session = $this->get('/v1/checkout/sessions/'.rawurlencode($sessionId));

        return $this->verifySession($session, $data);
    }

    /**
     * Ham webhook gövdesinin Stripe-Signature başlığını doğrular.
     *
     * İmza zaman damgası ile ham gövdenin nokta ile birleştirilmiş hâli
     * üzerinden HMAC-SHA256 ile hesaplanır ve sabit zamanlı karşılaştırılır.
     *
     * @throws PaymentFailedException Webhook gizli anahtarı tanımlı değilse
     * @throws InvalidSignatureException İmza eksik, bozuk veya süresi geçmişse
     */
    public function verifyWebhookSignature(?string $rawBody, string $signatureHeader, ?int $now = null): void
    {
        $secret = $this->webhookSecret();

        if ($secret === '') {
            throw new PaymentFailedException(
                message: 'Stripe webhook doğrulaması için webhook_secret zorunludur.',
                context: ['bank' => $this->config->bank],
            );
        }

        if ($rawBody === null || $rawBody === '') {
            throw new InvalidSignatureException($this->config->bank, [
                'reason' => 'missing_raw_body',
            ]);
        }

        $parsed = $this->parseSignatureHeader($signatureHeader);

        if ($parsed['timestamp'] === null || $parsed['signatures'] === []) {
            throw new InvalidSignatureException($this->config->bank, [
                'reason' => 'malformed_signature',
            ]);
        }

        $tolerance = $this->webhookTolerance();
        $currentTime = $now ?? time();

        if ($tolerance > 0 && abs($currentTime - $parsed['timestamp']) > $tolerance) {
            throw new InvalidSignatureException($this->config->bank, [
                'reason' => 'timestamp_expired',
            ]);
        }

        $expected = hash_hmac('sha256', $parsed['timestamp'].'.'.$rawBody, $secret);

        foreach ($parsed['signatures'] as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return;
            }
        }

        throw new InvalidSignatureException($this->config->bank, [
            'reason' => 'signature_mismatch',
        ]);
    }

    /**
     * Tam veya kısmi iade yapar.
     */
    protected function performRefund(RefundPaymentData $data): RefundResponse
    {
        $fields = str_starts_with($data->paymentId, 'ch_')
            ? ['charge' => $data->paymentId]
            : ['payment_intent' => $data->paymentId];

        $amount = $data->money();
        $amountKey = 'full';

        if ($amount !== null) {
            $stripeAmount = $this->toStripeAmount($amount);
            $fields['amount'] = (string) $stripeAmount;
            $amountKey = (string) $stripeAmount;
        }

        $reason = $data->meta('reason');

        if (is_string($reason) && in_array($reason, self::ALLOWED_REFUND_REASONS, true)) {
            $fields['reason'] = $reason;
        }

        $response = $this->post(
            path: '/v1/refunds',
            fields: $fields,
            idempotencyKey: sprintf('anadolupay-refund-%s-%s', $data->paymentId, $amountKey),
        );

        $status = $this->pick($response, ['status']);
        $approved = in_array($status, ['succeeded', 'pending'], true);

        return new RefundResponse(
            success: $approved,
            refundId: $this->pick($response, ['id']),
            errorMessage: $approved ? null : ($this->pick($response, ['failure_reason']) ?? 'Stripe iadesi başarısız oldu.'),
            raw: $response,
        );
    }

    /**
     * Yakalanmamış bir PaymentIntent kaydını iptal eder.
     */
    public function cancel(RefundPaymentData $data): RefundResponse
    {
        $response = $this->post(
            path: '/v1/payment_intents/'.rawurlencode($data->paymentId).'/cancel',
            fields: [],
            idempotencyKey: sprintf('anadolupay-cancel-%s', $data->paymentId),
        );

        $approved = $this->pick($response, ['status']) === 'canceled';

        return new RefundResponse(
            success: $approved,
            refundId: $this->pick($response, ['id']),
            errorMessage: $approved ? null : 'Stripe iptal işlemi onaylanmadı.',
            raw: $response,
        );
    }

    /**
     * Ön provizyonla bekletilen bir PaymentIntent tutarını yakalar.
     */
    public function capture(CapturePaymentData $data): PaymentResponse
    {
        $metaIntent = $data->meta('payment_intent');
        $intentId = is_string($metaIntent) && $metaIntent !== '' ? $metaIntent : $data->orderId;

        $fields = [];
        $amount = $data->money();
        $amountKey = 'full';

        if ($amount !== null) {
            $stripeAmount = $this->toStripeAmount($amount);
            $fields['amount_to_capture'] = (string) $stripeAmount;
            $amountKey = (string) $stripeAmount;
        }

        $response = $this->post(
            path: '/v1/payment_intents/'.rawurlencode($intentId).'/capture',
            fields: $fields,
            idempotencyKey: sprintf('anadolupay-capture-%s-%s', $intentId, $amountKey),
        );

        $approved = $this->pick($response, ['status']) === 'succeeded';

        return new PaymentResponse(
            success: $approved,
            paymentId: $this->pick($response, ['id']) ?? $intentId,
            errorMessage: $approved ? null : 'Stripe ön provizyon kapaması onaylanmadı.',
            raw: $response,
        );
    }

    /**
     * PaymentIntent veya Checkout Session durumunu sorgular.
     *
     * Kimlik cs_ ile başlıyorsa Checkout Session ucu, aksi hâlde
     * PaymentIntent ucu sorgulanır.
     *
     * @param  array<string, mixed>  $context
     */
    public function status(string $orderId, array $context = []): StatusResponse
    {
        if (str_starts_with($orderId, 'cs_')) {
            return $this->sessionStatus($orderId);
        }

        return $this->paymentIntentStatus($orderId);
    }

    /**
     * Checkout oturumu alanlarını hazırlar.
     *
     * @return array<string, scalar>
     */
    protected function buildCheckoutFields(CreatePaymentData $data): array
    {
        $productName = $data->metadata['product_name'] ?? null;
        $itemName = is_string($productName) && $productName !== ''
            ? $productName
            : 'Sipariş '.$data->orderId;

        $fields = [
            'mode' => 'payment',
            'client_reference_id' => $data->orderId,
            'metadata[order_id]' => $data->orderId,
            'success_url' => $this->successUrl($data),
            'cancel_url' => $this->failUrl($data),
            'line_items[0][price_data][currency]' => strtolower($data->currency),
            'line_items[0][price_data][unit_amount]' => (string) $this->toStripeAmount($data->money()),
            'line_items[0][price_data][product_data][name]' => $itemName,
            'line_items[0][quantity]' => '1',
            'payment_intent_data[metadata][order_id]' => $data->orderId,
        ];

        if ($data->preAuthorization) {
            $fields['payment_intent_data[capture_method]'] = 'manual';
        }

        $email = $data->customer['email'] ?? null;

        if (is_string($email) && $email !== '') {
            $fields['customer_email'] = $email;
        }

        return $fields;
    }

    /**
     * Sunucudan okunan Checkout Session kaydını beklenen sipariş bilgileriyle karşılaştırır.
     *
     * @param  array<string, mixed>  $session
     */
    protected function verifySession(array $session, VerifyPaymentData $data): VerificationResponse
    {
        $sessionId = $this->pick($session, ['id']);
        $paymentIntentId = $this->extractPaymentIntentId($session);
        $paymentId = $paymentIntentId ?? $sessionId;
        $paymentStatus = $this->pick($session, ['payment_status']);

        if ($paymentStatus === 'paid') {
            return $this->verifySessionFields(
                session: $session,
                data: $data,
                paymentId: $paymentId,
                actualAmount: $session['amount_total'] ?? null,
                actualCurrency: $this->pick($session, ['currency']),
                raw: $session,
            );
        }

        // Ön provizyonda Checkout oturumu tamamlanıp unpaid kalır ve PaymentIntent requires_capture olur.
        if (
            $paymentStatus !== 'unpaid'
            || $this->pick($session, ['status']) !== 'complete'
            || $paymentIntentId === null
        ) {
            return new VerificationResponse(
                success: false,
                paymentId: $paymentId,
                status: 'failed',
                raw: $session,
            );
        }

        $intent = $this->get('/v1/payment_intents/'.rawurlencode($paymentIntentId));
        $raw = ['session' => $session, 'payment_intent' => $intent];

        if (
            $this->pick($intent, ['status']) !== 'requires_capture'
            || $this->pick($intent, ['capture_method']) !== 'manual'
        ) {
            return new VerificationResponse(
                success: false,
                paymentId: $paymentId,
                status: 'failed',
                raw: $raw,
            );
        }

        $actualAmount = $intent['amount_capturable'] ?? $intent['amount'] ?? null;
        $actualCurrency = $this->pick($intent, ['currency']) ?? $this->pick($session, ['currency']);

        return $this->verifySessionFields(
            session: $session,
            data: $data,
            paymentId: $paymentId,
            actualAmount: $actualAmount,
            actualCurrency: $actualCurrency,
            raw: $raw,
        );
    }

    /**
     * Sipariş numarası, tutar ve para birimi değerlerini beklenen bağlamla karşılaştırır.
     *
     * @param  array<string, mixed>  $session
     * @param  array<string, mixed>  $raw
     */
    protected function verifySessionFields(
        array $session,
        VerifyPaymentData $data,
        ?string $paymentId,
        mixed $actualAmount,
        ?string $actualCurrency,
        array $raw,
    ): VerificationResponse {
        $expectedOrderId = $this->expectedOrderId($data);
        $actualOrderId = $this->pick($session, ['client_reference_id']);

        if ($expectedOrderId !== null && $actualOrderId !== $expectedOrderId) {
            return new VerificationResponse(
                success: false,
                paymentId: $paymentId,
                status: 'failed',
                raw: $raw,
            );
        }

        $expectedMoney = $this->resolveOrderMoney($data);

        if ($expectedMoney !== null) {
            if (! is_int($actualAmount) || $actualAmount !== $this->toStripeAmount($expectedMoney)) {
                return new VerificationResponse(
                    success: false,
                    paymentId: $paymentId,
                    status: 'failed',
                    raw: $raw,
                );
            }
        }

        $expectedCurrency = $data->order('currency');

        if (is_string($expectedCurrency) && $expectedCurrency !== '') {
            if ($actualCurrency === null || strtolower($actualCurrency) !== strtolower($expectedCurrency)) {
                return new VerificationResponse(
                    success: false,
                    paymentId: $paymentId,
                    status: 'failed',
                    raw: $raw,
                );
            }
        }

        return new VerificationResponse(
            success: true,
            paymentId: $paymentId,
            status: 'success',
            raw: $raw,
        );
    }

    /**
     * PaymentIntent ucundan durum sorgular.
     */
    protected function paymentIntentStatus(string $intentId): StatusResponse
    {
        $response = $this->get('/v1/payment_intents/'.rawurlencode($intentId));
        $rawStatus = $this->pick($response, ['status']);
        $mapped = $rawStatus !== null
            ? (self::PAYMENT_INTENT_STATUS_MAP[strtolower($rawStatus)] ?? StatusResponse::STATUS_UNKNOWN)
            : StatusResponse::STATUS_UNKNOWN;

        $currency = strtoupper($this->pick($response, ['currency'], 'TRY') ?? 'TRY');
        $amountRaw = $response['amount'] ?? null;
        $amount = is_int($amountRaw) ? $this->fromStripeAmount($amountRaw, $currency) : null;

        $metadata = is_array($response['metadata'] ?? null) ? $response['metadata'] : [];
        $orderId = isset($metadata['order_id']) && is_scalar($metadata['order_id'])
            ? (string) $metadata['order_id']
            : $intentId;

        return new StatusResponse(
            found: true,
            status: $mapped,
            orderId: $orderId,
            paymentId: $this->pick($response, ['id']) ?? $intentId,
            amount: $amount,
            raw: $response,
        );
    }

    /**
     * Checkout Session ucundan durum sorgular.
     */
    protected function sessionStatus(string $sessionId): StatusResponse
    {
        $response = $this->get('/v1/checkout/sessions/'.rawurlencode($sessionId));
        $paymentStatus = $this->pick($response, ['payment_status']);
        $sessionStatus = $this->pick($response, ['status']);

        $mapped = match (true) {
            $paymentStatus === 'paid' => StatusResponse::STATUS_PAID,
            $sessionStatus === 'expired' => StatusResponse::STATUS_FAILED,
            $sessionStatus === 'open' => StatusResponse::STATUS_PENDING,
            default => StatusResponse::STATUS_UNKNOWN,
        };

        $currency = strtoupper($this->pick($response, ['currency'], 'TRY') ?? 'TRY');
        $amountRaw = $response['amount_total'] ?? null;
        $amount = is_int($amountRaw) ? $this->fromStripeAmount($amountRaw, $currency) : null;

        return new StatusResponse(
            found: true,
            status: $mapped,
            orderId: $this->pick($response, ['client_reference_id']) ?? $sessionId,
            paymentId: $this->extractPaymentIntentId($response) ?? $sessionId,
            amount: $amount,
            raw: $response,
        );
    }

    /**
     * `performCreatePayment()` kendi akışını yürüttüğü için bu yol kullanılmaz.
     *
     * @return array<string, mixed>
     */
    protected function build3dFormFields(CreatePaymentData $data): array
    {
        return [];
    }

    /**
     * `performVerify()` kendi akışını yürüttüğü için bu yol kullanılmaz.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function checkCallbackHash(array $payload): bool
    {
        return false;
    }

    /**
     * `performVerify()` kendi akışını yürüttüğü için bu yol kullanılmaz.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function is3dAuthSuccess(array $payload): bool
    {
        return false;
    }

    /**
     * `performVerify()` kendi akışını yürüttüğü için bu yol kullanılmaz.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function provision(array $payload): array
    {
        return [];
    }

    /**
     * `performVerify()` kendi akışını yürüttüğü için bu yol kullanılmaz.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function mapCallbackResponse(array $payload): VerificationResponse
    {
        return new VerificationResponse(
            success: false,
            paymentId: $this->extractOrderId($payload),
            status: 'failed',
            raw: $payload,
        );
    }

    /**
     * `performVerify()` kendi akışını yürüttüğü için bu yol kullanılmaz.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $provision
     */
    protected function mapProvisionResponse(array $payload, array $provision): VerificationResponse
    {
        return new VerificationResponse(
            success: false,
            paymentId: $this->extractOrderId($payload),
            status: 'failed',
            raw: ['callback' => $payload, 'provision' => $provision],
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function extractOrderId(array $payload): ?string
    {
        return $this->pick($payload, ['client_reference_id', 'order_id', 'session_id', 'id']);
    }

    /**
     * Money nesnesini Stripe API'sinin beklediği en küçük birim tam sayısına çevirir.
     */
    protected function toStripeAmount(Money $money): int
    {
        $currency = strtoupper($money->currency);

        if (in_array($currency, self::ZERO_DECIMAL_CURRENCIES, true)) {
            if ($money->minorUnits % 100 !== 0) {
                throw new PaymentFailedException(
                    message: sprintf("Sıfır ondalıklı '%s' para birimi küsuratlı tutar kabul etmez.", $currency),
                    context: ['bank' => $this->config->bank, 'currency' => $currency],
                );
            }

            return intdiv($money->minorUnits, 100);
        }

        if (in_array($currency, self::THREE_DECIMAL_CURRENCIES, true)) {
            return $money->minorUnits * 10;
        }

        return $money->minorUnits;
    }

    /**
     * Stripe'tan dönen en küçük birim tam sayısını Money nesnesine çevirir.
     */
    protected function fromStripeAmount(int $amount, string $currency): Money
    {
        $normalized = strtoupper($currency);

        if (in_array($normalized, self::ZERO_DECIMAL_CURRENCIES, true)) {
            return Money::fromMinorUnits($amount * 100, $normalized);
        }

        if (in_array($normalized, self::THREE_DECIMAL_CURRENCIES, true)) {
            return Money::fromMinorUnits(intdiv($amount, 10), $normalized);
        }

        return Money::fromMinorUnits($amount, $normalized);
    }

    /**
     * Form kodlu POST isteği gönderir.
     *
     * @param  array<string, scalar>  $fields
     * @return array<string, mixed>
     */
    protected function post(string $path, array $fields, string $idempotencyKey): array
    {
        $headers = $this->apiHeaders() + ['Idempotency-Key' => $idempotencyKey];
        $response = $this->client->postForm($this->endpointUrl($path), $fields, $headers);
        $this->assertNoError($response);

        return $response;
    }

    /**
     * GET isteği gönderir.
     *
     * @return array<string, mixed>
     */
    protected function get(string $path): array
    {
        $response = $this->client->get($this->endpointUrl($path), $this->apiHeaders());
        $this->assertNoError($response);

        return $response;
    }

    /**
     * Stripe API isteklerinin ortak başlıklarını oluşturur.
     *
     * @return array<string, string>
     */
    protected function apiHeaders(): array
    {
        $this->config->require(['secretKey']);

        $headers = [
            'Authorization' => 'Bearer '.$this->config->secretKey,
            'Accept' => 'application/json',
        ];

        $apiVersion = $this->config->extra('api_version', self::DEFAULT_API_VERSION);

        if (is_string($apiVersion) && $apiVersion !== '') {
            $headers['Stripe-Version'] = $apiVersion;
        }

        return $headers;
    }

    /**
     * Stripe hata nesnesini kontrol eder ve hassas bilgi sızdırmadan istisna fırlatır.
     *
     * @param  array<string, mixed>  $response
     */
    protected function assertNoError(array $response): void
    {
        if (! isset($response['error']) || ! is_array($response['error'])) {
            return;
        }

        $error = $response['error'];
        $message = isset($error['message']) && is_string($error['message']) && $error['message'] !== ''
            ? $error['message']
            : 'Stripe isteği başarısız oldu.';

        throw new PaymentFailedException(
            message: $message,
            context: [
                'bank' => $this->config->bank,
                'error_type' => isset($error['type']) && is_string($error['type']) ? $error['type'] : null,
                'error_code' => isset($error['code']) && is_string($error['code']) ? $error['code'] : null,
            ],
        );
    }

    protected function endpointUrl(string $path): string
    {
        return rtrim($this->config->endpoint('payment_api'), '/').$path;
    }

    protected function webhookSecret(): string
    {
        $secret = $this->config->extra('webhook_secret', '');

        return is_string($secret) ? trim($secret) : '';
    }

    protected function webhookTolerance(): int
    {
        $tolerance = $this->config->extra('webhook_tolerance', self::DEFAULT_WEBHOOK_TOLERANCE);

        return is_numeric($tolerance) ? (int) $tolerance : self::DEFAULT_WEBHOOK_TOLERANCE;
    }

    /**
     * Stripe-Signature başlığından zaman damgasını ve v1 imzalarını ayırır.
     *
     * @return array{timestamp: int|null, signatures: list<string>}
     */
    protected function parseSignatureHeader(string $header): array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $segment) {
            $parts = explode('=', trim($segment), 2);

            if (count($parts) !== 2) {
                continue;
            }

            [$key, $value] = [trim($parts[0]), trim($parts[1])];

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        return [
            'timestamp' => $timestamp,
            'signatures' => $signatures,
        ];
    }

    /**
     * HTTP başlık dizisinden verilen başlığı harf duyarsız okur.
     *
     * @param  array<string, mixed>  $headers
     */
    protected function headerValue(array $headers, string $name): ?string
    {
        $target = strtolower($name);

        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== $target) {
                continue;
            }

            if (is_array($value)) {
                $first = $value[0] ?? null;

                return is_string($first) && $first !== '' ? $first : null;
            }

            return is_string($value) && $value !== '' ? $value : null;
        }

        return null;
    }

    /**
     * Doğrulama verisinden Checkout Session kimliğini çıkarır.
     */
    protected function extractSessionId(VerifyPaymentData $data): ?string
    {
        $fromOrder = $data->order('session_id');

        if (is_string($fromOrder) && $fromOrder !== '') {
            return $fromOrder;
        }

        $fromPayload = $this->pick($data->payload, ['session_id', 'id']);

        if ($fromPayload !== null && str_starts_with($fromPayload, 'cs_')) {
            return $fromPayload;
        }

        // Webhook event yükünde oturum nesnesi data.object altında bulunur.
        $eventData = $data->payload['data'] ?? null;

        if (is_array($eventData) && is_array($eventData['object'] ?? null)) {
            $objectId = $eventData['object']['id'] ?? null;

            if (is_string($objectId) && str_starts_with($objectId, 'cs_')) {
                return $objectId;
            }
        }

        return $fromPayload;
    }

    /**
     * Checkout Session yanıtından PaymentIntent kimliğini okur.
     *
     * @param  array<string, mixed>  $session
     */
    protected function extractPaymentIntentId(array $session): ?string
    {
        $intent = $session['payment_intent'] ?? null;

        if (is_string($intent) && $intent !== '') {
            return $intent;
        }

        if (is_array($intent) && isset($intent['id']) && is_string($intent['id']) && $intent['id'] !== '') {
            return $intent['id'];
        }

        return null;
    }

    /**
     * Sipariş bağlamında beklenen sipariş numarasını okur.
     */
    protected function expectedOrderId(VerifyPaymentData $data): ?string
    {
        $id = $data->order('id') ?? $data->order('order_id');

        return is_string($id) && $id !== '' ? $id : null;
    }
}
