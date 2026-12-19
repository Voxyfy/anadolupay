<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Psr\Log\AbstractLogger;
use Voxyfy\AnadoluPay\AnadoluPay;
use Voxyfy\AnadoluPay\DTO\CreatePaymentData;
use Voxyfy\AnadoluPay\DTO\RefundPaymentData;
use Voxyfy\AnadoluPay\DTO\VerifyPaymentData;
use Voxyfy\AnadoluPay\Exceptions\AnadoluPayException;
use Voxyfy\AnadoluPay\Exceptions\InvalidSignatureException;
use Voxyfy\AnadoluPay\Exceptions\PaymentFailedException;
use Voxyfy\AnadoluPay\Gateways\Bank\GarantiGateway;
use Voxyfy\AnadoluPay\Gateways\Bank\InterPosGateway;
use Voxyfy\AnadoluPay\Gateways\Bank\PayForGateway;
use Voxyfy\AnadoluPay\Gateways\Bank\PosNetGateway;
use Voxyfy\AnadoluPay\Gateways\Bank\PosNetV1Gateway;
use Voxyfy\AnadoluPay\Gateways\Provider\AkbankPosGateway;
use Voxyfy\AnadoluPay\Gateways\Provider\MokaGateway;
use Voxyfy\AnadoluPay\Gateways\Provider\ParatikaGateway;
use Voxyfy\AnadoluPay\Gateways\Provider\ToslaGateway;
use Voxyfy\AnadoluPay\Support\Bank\BankConfig;
use Voxyfy\AnadoluPay\Support\Bank\BankHttpClient;
use Voxyfy\AnadoluPay\Support\Bank\SensitiveDataScrubber;
use Voxyfy\AnadoluPay\Support\IyzicoSignatureValidator;
use Voxyfy\AnadoluPay\Tests\Support\BankTestConfig;
use Voxyfy\AnadoluPay\Tests\Support\CallsProtected;

/**
 * Güvenlik regresyon testleri. Şartname specs/guvenlik-1.md dosyasındadır.
 *
 * Her madde için istismar senaryosu reddedilmeli. Mevcut geçerli banka
 * dönüşleri (fixture) çalışmaya devam etmelidir.
 */
describe('M3 — Moka CodeForHash enjeksiyonu', function () {
    it('callback içindeki CodeForHash ile üretilen sahte başarıyı reddeder', function () {
        $gateway = BankTestConfig::make(MokaGateway::class, [
            'merchant_id' => 'DEALER1',
            'username' => 'apiuser',
            'password' => 'apipass',
            'endpoints' => ['payment_api' => 'https://service.refmokaunited.com'],
        ]);

        $attackerCode = 'SALDIRGAN-KODU';
        $forgedHash = hash('sha256', strtoupper($attackerCode).'T');

        $gateway->verify(new VerifyPaymentData(
            payload: [
                'CodeForHash' => $attackerCode,
                'hashValue' => $forgedHash,
                'resultCode' => '',
                'resultMessage' => '',
                'trxCode' => 'ORDER-FAKE',
                'OtherTrxCode' => 'ORDER-1',
            ],
            order: ['code_for_hash' => '9FDFBDFC-42C5-417E-AA93-E4D9D5312AAC'],
        ));
    })->throws(InvalidSignatureException::class);

    it('küçük harfli codeforhash ile üretilen sahte başarıyı da reddeder', function () {
        $gateway = BankTestConfig::make(MokaGateway::class, [
            'merchant_id' => 'DEALER1',
            'username' => 'apiuser',
            'password' => 'apipass',
            'endpoints' => ['payment_api' => 'https://service.refmokaunited.com'],
        ]);

        $attackerCode = 'SALDIRGAN-KODU';
        $forgedHash = hash('sha256', strtoupper($attackerCode).'T');

        $gateway->verify(new VerifyPaymentData(
            payload: [
                'codeforhash' => $attackerCode,
                'hashValue' => $forgedHash,
                'resultCode' => '',
                'resultMessage' => '',
                'trxCode' => 'ORDER-FAKE',
                'OtherTrxCode' => 'ORDER-1',
            ],
            order: ['code_for_hash' => '9FDFBDFC-42C5-417E-AA93-E4D9D5312AAC'],
        ));
    })->throws(InvalidSignatureException::class);
});

describe('M1 — İmzalı alan listesi daraltma saldırısı (hashparams=zz, zz=V)', function () {
    it('Garanti: hashparams=zz, zz=V kalıbıyla üretilen sahte callback’i reddeder', function () {
        $gateway = BankTestConfig::make(GarantiGateway::class);
        $forged = strtoupper(hash('sha512', 'V'.'SECRETKEY'));

        $gateway->verify(new VerifyPaymentData([
            'hashparams' => 'zz',
            'zz' => 'V',
            'hash' => $forged,
            'orderid' => 'ORDER-1',
            'mdstatus' => '1',
            'procreturncode' => '00',
            'secure3dsecuritylevel' => '3D_PAY',
        ]));
    })->throws(InvalidSignatureException::class);

    it('InterPos: HASHPARAMS=zz, zz=V kalıbıyla üretilen sahte callback’i reddeder', function () {
        $gateway = BankTestConfig::make(InterPosGateway::class);
        $forged = base64_encode(hash('sha1', 'V'.'SECRETKEY', true));

        $gateway->verify(new VerifyPaymentData([
            'HASHPARAMS' => 'zz',
            'zz' => 'V',
            'HASH' => $forged,
            'OrderId' => 'ORDER-1',
            '3DStatus' => '1',
            'ProcReturnCode' => '00',
            'SecureType' => '3DPay',
        ]));
    })->throws(InvalidSignatureException::class);

    it('Akbank POS: hashParams=zz, zz=V kalıbıyla üretilen sahte callback’i reddeder', function () {
        $gateway = BankTestConfig::make(AkbankPosGateway::class);
        $forged = base64_encode(hash_hmac('sha512', 'V', 'SECRETKEY', true));

        $gateway->verify(new VerifyPaymentData([
            'hashParams' => 'zz',
            'zz' => 'V',
            'hash' => $forged,
            'orderId' => 'ORDER-1',
            'responseCode' => 'VPS-0000',
            'mdStatus' => '1',
            'paymentModel' => '3D_PAY',
        ]));
    })->throws(InvalidSignatureException::class);

    it('Tosla: HashParameters=zz, zz=V kalıbıyla üretilen sahte callback’i reddeder', function () {
        $gateway = BankTestConfig::make(ToslaGateway::class);
        $forged = base64_encode(hash('sha512', 'SECRETKEY'.'V', true));

        $gateway->verify(new VerifyPaymentData([
            'HashParameters' => 'zz',
            'zz' => 'V',
            'Hash' => $forged,
            'OrderId' => 'ORDER-1',
            'MdStatus' => '1',
            'BankResponseCode' => '00',
            'RequestStatus' => '1',
            'TransactionId' => 'TX-FAKE',
        ]));
    })->throws(InvalidSignatureException::class);

    it('PosNet v1: MacParams=zz, zz=V kalıbıyla üretilen sahte callback’i reddeder', function () {
        Http::fake(['bank.test/*' => Http::response([
            'ServiceResponseData' => ['ResponseCode' => '00'],
            'ReferenceCode' => 'REF-FAKE',
        ])]);

        $gateway = BankTestConfig::make(PosNetV1Gateway::class, [
            'extra' => ['posnet_id' => 'PN-1'],
        ]);
        $forged = base64_encode(hash('sha256', 'V'.'SECRETKEY', true));

        $gateway->verify(new VerifyPaymentData([
            'MacParams' => 'zz',
            'zz' => 'V',
            'Mac' => $forged,
            'OrderId' => '0000000000000ORDER-1',
            'MdStatus' => '1',
            'Amount' => '19990',
        ]));
    })->throws(InvalidSignatureException::class);

    it('Akbank POS: gerçek banka fixture dönüşü geçerli kalır', function () {
        $gateway = BankTestConfig::make(AkbankPosGateway::class, [
            'secret_key' => '3230323330393034313735303032363031353172675f357637355f3273387373745f7233725f73323333383737335f323272383774767276327672323531355f',
        ]);

        $payload = [
            'txnCode' => '3001',
            'responseCode' => 'VPS-0000',
            'responseMessage' => 'BAŞARILI',
            'txnDateTime' => '2026-08-10T00:45:14.000',
            'merchantSafeId' => '2023090417500272654BD9A49CF07574',
            'terminalSafeId' => '2023090417500284633D137A249DBBEB',
            'orderId' => 'TEST-S1VMRISGKX',
            'secureId' => 'NEN3cjFKaDZIaDlnajM4RXRzSTY=',
            'secureEcomInd' => '02',
            'mdStatus' => '1',
            'secureData' => 'kBMrDwEgAAAAAAAAAAAAAAAAAAAA',
            'secureMd' => 'F34CC3A09A105540325226366434ABFFDCC3C67878A4870BF6C330D2E4E595CF',
            'maskedCardNumber' => '557829******1055',
            'amount' => '100.00',
            'installCount' => '1',
            'okUrl' => 'https://anadolupay-laravel.test/payment/callback?driver=akbank-pos&order=TEST-S1VMRISGKX',
            'failUrl' => 'https://anadolupay-laravel.test/payment/callback?driver=akbank-pos&order=TEST-S1VMRISGKX',
            'hashParams' => 'txnCode+responseCode+responseMessage+txnDateTime+merchantSafeId+terminalSafeId+orderId+secureId+secureEcomInd+mdStatus+secureData+secureMd+maskedCardNumber+amount+installCount+okUrl+failUrl',
            'hash' => 'akaMTXqoq0YkH13hUGumSeaU6uCijvKctlnuBDbMJJA9zl0KMNKjhbi6wsOs5Q04UO0DqoPwQwv9BvZcyKAn3A==',
        ];

        expect(CallsProtected::call($gateway, 'checkCallbackHash', $payload))->toBeTrue();
    });

    it('Tosla: gerçek banka fixture dönüşü geçerli kalır', function () {
        $gateway = BankTestConfig::make(ToslaGateway::class, [
            'merchant_id' => '1000000494',
            'username' => 'POS_ENT_Test_001',
            'secret_key' => 'POS_ENT_Test_001!*!*',
        ]);

        $payload = [
            'ClientId' => '1000000494',
            'OrderId' => 'TEST-XMIGIWCM42',
            'MdStatus' => '1',
            'ThreeDSessionId' => 'PBD27BF79FCC74434AA09E42D548770D056FC34022525435C8A726520E8549468',
            'BankResponseCode' => '00',
            'BankResponseMessage' => null,
            'RequestStatus' => '1',
            'HashParameters' => 'ClientId,ApiUser,OrderId,MdStatus,BankResponseCode,BankResponseMessage,RequestStatus',
            'Hash' => 'k/59H7yIOeZXMm/SxuA1+81g0lrWqPdE9lXZ2Z6kR+clnCYAey8iUBxJ2UsQD+dBsiuRGl0N+39FUfB5m07tNg==',
        ];

        expect(CallsProtected::call($gateway, 'checkCallbackHash', $payload))->toBeTrue();
    });

    it('Garanti: gerçek biçimli hashparams ile geçerli dönüş kabul edilir', function () {
        $gateway = BankTestConfig::make(GarantiGateway::class);
        $hashParams = 'clientid:oid:authcode:procreturncode:response:mdstatus:cavv:eci:md:rnd:';
        $payload = [
            'clientid' => 'TERMINAL1',
            'oid' => 'ORDER-1',
            'authcode' => '123456',
            'procreturncode' => '00',
            'response' => 'Approved',
            'mdstatus' => '1',
            'cavv' => 'CAVV-1',
            'eci' => '05',
            'md' => 'MD-1',
            'rnd' => 'RND-1',
            'hashparams' => $hashParams,
        ];
        $values = '';
        foreach (explode(':', $hashParams) as $field) {
            if ($field !== '') {
                $values .= $payload[$field];
            }
        }
        $payload['hash'] = strtoupper(hash('sha512', $values.'SECRETKEY'));

        expect(CallsProtected::call($gateway, 'checkCallbackHash', $payload))->toBeTrue();
    });

    it('Garanti: oid ve orderid değerleri farklıysa dönüş reddedilir', function () {
        $gateway = BankTestConfig::make(GarantiGateway::class);
        $hashParams = 'clientid:oid:authcode:procreturncode:response:mdstatus:cavv:eci:md:rnd:';
        $payload = [
            'clientid' => 'TERMINAL1',
            'oid' => 'ORDER-A',
            'orderid' => 'ORDER-B',
            'authcode' => '123456',
            'procreturncode' => '00',
            'response' => 'Approved',
            'mdstatus' => '1',
            'cavv' => 'CAVV-1',
            'eci' => '05',
            'md' => 'MD-1',
            'rnd' => 'RND-1',
            'hashparams' => $hashParams,
        ];
        $values = '';
        foreach (explode(':', $hashParams) as $field) {
            if ($field !== '') {
                $values .= $payload[$field];
            }
        }
        $payload['hash'] = strtoupper(hash('sha512', $values.'SECRETKEY'));

        expect(CallsProtected::call($gateway, 'checkCallbackHash', $payload))->toBeFalse();

        expect(fn () => $gateway->verify(new VerifyPaymentData($payload)))
            ->toThrow(InvalidSignatureException::class);
    });

    it('PosNet v1: gerçek biçimli MacParams ile geçerli dönüş kabul edilir', function () {
        Http::fake(['bank.test/*' => Http::response([
            'ServiceResponseData' => ['ResponseCode' => '00'],
            'ReferenceCode' => 'REF-OK',
        ])]);

        $gateway = BankTestConfig::make(PosNetV1Gateway::class, [
            'extra' => ['posnet_id' => 'PN-1'],
        ]);

        $macParams = 'ECI:CAVV:MdStatus:MdErrorMessage:MD:SecureTransactionId';
        $payload = [
            'ECI' => '05',
            'CAVV' => 'CAVV-1',
            'MdStatus' => '1',
            'MdErrorMessage' => '',
            'MD' => 'MD-1',
            'SecureTransactionId' => 'STX-1',
            'OrderId' => '0000000000000ORDER-1',
            'Amount' => '19990',
            'MacParams' => $macParams,
        ];
        $values = '';
        foreach (explode(':', $macParams) as $field) {
            $values .= $payload[$field];
        }
        $payload['Mac'] = base64_encode(hash('sha256', $values.'SECRETKEY', true));

        expect(CallsProtected::call($gateway, 'checkCallbackHash', $payload))->toBeTrue();

        $result = $gateway->verify(new VerifyPaymentData($payload));

        expect($result->success)->toBeTrue()
            ->and($result->paymentId)->toBe('REF-OK');
    });
});

describe('M2 — İmzasız ödeme modeli alanı ile provizyon atlama', function () {
    it('Garanti: imzasız secure3dsecuritylevel=3D_PAY eklenince provizyon atlanmaz', function () {
        Http::fake([
            'bank.test/*' => Http::response(
                '<GVPSResponse><Transaction><Response><Code>00</Code><Message>Approved</Message></Response>'
                .'<RetrefNum>RRN-1</RetrefNum></Transaction></GVPSResponse>'
            ),
        ]);

        $gateway = BankTestConfig::make(GarantiGateway::class);
        $fields = ['orderid', 'mdstatus', 'procreturncode', 'txnamount', 'txncurrencycode'];
        $payload = [
            'orderid' => 'ORDER-1',
            'mdstatus' => '1',
            'procreturncode' => '00',
            'txnamount' => '19990',
            'txncurrencycode' => '949',
            'cavv' => 'CAVV-1',
            'eci' => '05',
            'xid' => 'XID-1',
            'md' => 'MD-1',
            'hashparams' => implode(':', $fields),
            // İmza listesinde olmayan model alanı saldırgan tarafından eklenir.
            'secure3dsecuritylevel' => '3D_PAY',
        ];
        $values = implode('', array_map(fn (string $k) => $payload[$k], $fields));
        $payload['hash'] = strtoupper(hash('sha512', $values.'SECRETKEY'));

        $gateway->verify(new VerifyPaymentData($payload));

        Http::assertSentCount(1);
    });

    it('InterPos: imzasız SecureType=3DPay eklenince provizyon atlanmaz', function () {
        Http::fake([
            'bank.test/*' => Http::response('ProcReturnCode=00&TransId=TX-1'),
        ]);

        $gateway = BankTestConfig::make(InterPosGateway::class);
        $fields = ['OrderId', '3DStatus', 'ProcReturnCode', 'PurchAmount'];
        $payload = [
            'OrderId' => 'ORDER-1',
            '3DStatus' => '1',
            'ProcReturnCode' => '00',
            'PurchAmount' => '199.9',
            'Currency' => '949',
            'MD' => 'MD-1',
            'PayerAuthenticationCode' => 'CAVV-1',
            'HASHPARAMS' => implode(':', $fields),
            // İmza listesinde olmayan model alanı saldırgan tarafından eklenir.
            'SecureType' => '3DPay',
        ];
        $values = implode('', array_map(fn (string $k) => $payload[$k], $fields));
        $payload['HASH'] = base64_encode(hash('sha1', $values.'SECRETKEY', true));

        $gateway->verify(new VerifyPaymentData($payload));

        Http::assertSentCount(1);
    });

    it('Akbank POS: imzasız paymentModel=3D_PAY eklenince provizyon atlanmaz', function () {
        Http::fake([
            'bank.test/*' => Http::response([
                'responseCode' => 'VPS-0000',
                'transaction' => ['rrn' => 'RRN-1'],
            ]),
        ]);

        $gateway = BankTestConfig::make(AkbankPosGateway::class, [
            'secret_key' => '3230323330393034313735303032363031353172675f357637355f3273387373745f7233725f73323333383737335f323272383774767276327672323531355f',
        ]);

        $payload = [
            'txnCode' => '3001',
            'responseCode' => 'VPS-0000',
            'responseMessage' => 'BAŞARILI',
            'txnDateTime' => '2026-08-10T00:45:14.000',
            'merchantSafeId' => '2023090417500272654BD9A49CF07574',
            'terminalSafeId' => '2023090417500284633D137A249DBBEB',
            'orderId' => 'TEST-S1VMRISGKX',
            'secureId' => 'NEN3cjFKaDZIaDlnajM4RXRzSTY=',
            'secureEcomInd' => '02',
            'mdStatus' => '1',
            'secureData' => 'kBMrDwEgAAAAAAAAAAAAAAAAAAAA',
            'secureMd' => 'F34CC3A09A105540325226366434ABFFDCC3C67878A4870BF6C330D2E4E595CF',
            'maskedCardNumber' => '557829******1055',
            'amount' => '100.00',
            'installCount' => '1',
            'okUrl' => 'https://anadolupay-laravel.test/payment/callback?driver=akbank-pos&order=TEST-S1VMRISGKX',
            'failUrl' => 'https://anadolupay-laravel.test/payment/callback?driver=akbank-pos&order=TEST-S1VMRISGKX',
            'hashParams' => 'txnCode+responseCode+responseMessage+txnDateTime+merchantSafeId+terminalSafeId+orderId+secureId+secureEcomInd+mdStatus+secureData+secureMd+maskedCardNumber+amount+installCount+okUrl+failUrl',
            'hash' => 'akaMTXqoq0YkH13hUGumSeaU6uCijvKctlnuBDbMJJA9zl0KMNKjhbi6wsOs5Q04UO0DqoPwQwv9BvZcyKAn3A==',
            // Gerçek dönüşte imzalanmayan model alanı saldırgan tarafından eklenir.
            'paymentModel' => '3D_PAY',
        ];

        $gateway->verify(new VerifyPaymentData($payload));

        Http::assertSentCount(1);
    });

    it('PayFor: imzasız SecureType=3DPay eklenince provizyon atlanmaz', function () {
        Http::fake([
            'bank.test/*' => Http::response(
                '<PayforResponse><ProcReturnCode>00</ProcReturnCode><TransId>TX-1</TransId></PayforResponse>'
            ),
        ]);

        $gateway = BankTestConfig::make(PayForGateway::class);
        $payload = [
            'OrderId' => 'ORDER-1',
            'AuthCode' => 'AUTH-1',
            'ProcReturnCode' => '00',
            '3DStatus' => '1',
            'ResponseRnd' => 'RND-1',
            'RequestGuid' => 'GUID-1',
            // PayFor imzasında yer almayan model alanı saldırgan tarafından eklenir.
            'SecureType' => '3DPay',
        ];
        $payload['ResponseHash'] = base64_encode(hash(
            'sha1',
            'MERCHANT1'.'SECRETKEY'.'ORDER-1'.'AUTH-1'.'00'.'1'.'RND-1'.'apiuser',
            true,
        ));

        $gateway->verify(new VerifyPaymentData($payload));

        Http::assertSentCount(1);
    });

    it('Paratika: auth3DToken silinince provizyon atlanıp başarı dönmez', function () {
        // Banka SALE isteğini reddediyor. Provizyon atlanırsa sahte başarı döner.
        Http::fake([
            'entegrasyon.paratika.com.tr/*' => Http::response([
                'responseCode' => '99',
                'responseMsg' => 'Declined',
            ]),
        ]);

        $gateway = BankTestConfig::make(ParatikaGateway::class, [
            'merchant_id' => '700100000',
            'username' => 'api@shop.test',
            'password' => 'apipass',
            'secret_key' => 'SECRET',
            'endpoints' => [
                'payment_api' => 'https://entegrasyon.paratika.com.tr/paratika/api/v2',
                'gateway_3d' => 'https://entegrasyon.paratika.com.tr/paratika/api/v2/post/sale3d',
                'gateway_3d_auth' => 'https://entegrasyon.paratika.com.tr/paratika/api/v2/post/auth3d',
                'gateway_3d_host' => 'https://entegrasyon.paratika.com.tr/payment',
            ],
        ]);

        $payload = [
            'merchantPaymentId' => 'ORDER-1',
            'customerId' => 'Customer-1',
            'sessionToken' => 'VYD7AXJ6C446GIN55V6KKOB677VRTOZH',
            'responseCode' => '00',
            'responseMsg' => 'Approved',
            'random' => 'tpN2ynMYAn',
            'pgTranId' => '17012ONNI07013454',
            // auth3DToken saldırgan tarafından silindi. Sipariş bağlamında 3D Pay belirtilmedi.
        ];
        $payload['sdSha512'] = hash('sha512', implode('|', [
            $payload['merchantPaymentId'],
            $payload['customerId'],
            $payload['sessionToken'],
            $payload['responseCode'],
            $payload['random'],
            'SECRET',
        ]));

        $result = $gateway->verify(new VerifyPaymentData($payload));

        expect($result->success)->toBeFalse();
        Http::assertSentCount(1);
    });
});

describe('M5 — fake sürücüsü ortam kısıtı', function () {
    it('production ortamında fake sürücüsü çözümlenmez', function () {
        $previousEnv = app()->environment();
        app()->detectEnvironment(fn () => 'production');

        try {
            (new AnadoluPay)->driver('fake');
        } finally {
            app()->detectEnvironment(fn () => $previousEnv);
        }
    })->throws(AnadoluPayException::class);
});

describe('M7 — PosNet istek logunda kart verisi maskeleme', function () {
    it('PosNet 3D isteği logunda kart numarası ve CVV geçmez', function () {
        Http::fake([
            'bank.test/api' => Http::response(
                '<?xml version="1.0" encoding="ISO-8859-9"?><posnetResponse><approved>1</approved>'
                .'<oosRequestDataResponse><data1>D1</data1><data2>D2</data2><sign>S</sign>'
                .'</oosRequestDataResponse></posnetResponse>',
                200,
            ),
        ]);

        $logger = new class extends AbstractLogger
        {
            /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, Stringable|string $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => (string) $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }

            public function dump(): string
            {
                return json_encode($this->records, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
            }
        };

        $config = BankConfig::fromArray('yapikredi', [
            'merchant_id' => 'MERCHANT1',
            'terminal_id' => 'TERMINAL1',
            'username' => 'apiuser',
            'password' => 'apipass',
            'secret_key' => 'SECRETKEY',
            'extra' => ['posnet_id' => '9644'],
            'endpoints' => [
                'payment_api' => 'https://bank.test/api',
                'gateway_3d' => 'https://bank.test/3d',
            ],
        ]);

        $gateway = new PosNetGateway($config, new BankHttpClient(logger: $logger, bank: 'yapikredi'));
        $gateway->createPayment(BankTestConfig::order());

        $dump = urldecode($logger->dump());

        expect($logger->records)->not->toBeEmpty()
            ->and($dump)->not->toContain('4155650100416111')
            ->and($dump)->not->toContain('<cvc>123</cvc>');
    });
});

describe('M11 — iyzico imza doğrulayıcı sıkılaştırması', function () {
    it('InvalidSignatureException context’inde beklenen imzayı (expected) sızdırmaz', function () {
        $validator = new IyzicoSignatureValidator(secretKey: 'sandbox-secret-key', enabled: true);

        try {
            $validator->validateCallback([
                'conversationData' => 'CONV-DATA',
                'conversationId' => 'CONV-1',
                'mdStatus' => '1',
                'paymentId' => '12345',
                'status' => 'success',
                'signature' => 'sahte-imza',
            ]);
            test()->fail('InvalidSignatureException bekleniyordu.');
        } catch (InvalidSignatureException $exception) {
            expect($exception->context)->not->toHaveKey('expected');
        }
    });

    it('boş secret_key ile üretilmiş imzayı reddeder', function () {
        $validator = new IyzicoSignatureValidator(secretKey: '', enabled: true);

        $forged = hash_hmac('sha256', 'CONV-DATA:CONV-1:1:12345:success', '');

        $validator->validateCallback([
            'conversationData' => 'CONV-DATA',
            'conversationId' => 'CONV-1',
            'mdStatus' => '1',
            'paymentId' => '12345',
            'status' => 'success',
            'signature' => $forged,
        ]);
    })->throws(AnadoluPayException::class);
});

describe('M12 — Garanti tutarsız iade koruması', function () {
    it('tutar verilmeden yapılan iadede 1 kuruş göndermez ve hata verir', function () {
        Http::fake([
            'bank.test/*' => Http::response(
                '<GVPSResponse><Transaction><Response><Code>00</Code><Message>Approved</Message></Response>'
                .'<RetrefNum>RRN-REFUND</RetrefNum></Transaction></GVPSResponse>'
            ),
        ]);

        $gateway = BankTestConfig::make(GarantiGateway::class);

        expect(fn () => $gateway->refund(new RefundPaymentData(
            paymentId: 'ORDER-1',
            amount: null,
            metadata: ['ref_ret_num' => 'RRN-1'],
        )))->toThrow(PaymentFailedException::class);

        Http::assertNothingSent();
    });
});

describe('M6 — Provizyon tutar bağlamı doğrulaması', function () {
    it('Garanti: order amount ile callback tutarı farklıysa reddedilir', function () {
        Http::fake();

        $gateway = BankTestConfig::make(GarantiGateway::class, ['verify_hash' => false]);

        expect(fn () => $gateway->verify(new VerifyPaymentData(
            payload: [
                'orderid' => 'ORDER-1',
                'mdstatus' => '1',
                'txnamount' => '100',
                'txncurrencycode' => '949',
                'cavv' => 'CAVV-1',
                'eci' => '05',
                'xid' => 'XID-1',
                'md' => 'MD-1',
            ],
            order: ['amount' => 100.00, 'currency' => 'TRY'],
        )))->toThrow(PaymentFailedException::class);

        Http::assertNothingSent();
    });

    it('Garanti: order amount ile callback tutarı eşitse provizyon order tutarıyla gider', function () {
        Http::fake([
            'bank.test/*' => Http::response(
                '<GVPSResponse><Transaction><Response><Code>00</Code><Message>Approved</Message></Response>'
                .'<RetrefNum>RRN-1</RetrefNum></Transaction></GVPSResponse>'
            ),
        ]);

        $gateway = BankTestConfig::make(GarantiGateway::class, ['verify_hash' => false]);

        $result = $gateway->verify(new VerifyPaymentData(
            payload: [
                'orderid' => 'ORDER-1',
                'mdstatus' => '1',
                'txnamount' => '10000',
                'txncurrencycode' => '949',
                'cavv' => 'CAVV-1',
                'eci' => '05',
                'xid' => 'XID-1',
                'md' => 'MD-1',
            ],
            order: ['amount' => 100.00, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeTrue();
        Http::assertSent(fn ($request) => str_contains($request->body(), '<Amount>10000</Amount>'));
    });

    it('Akbank POS: order amount ile callback tutarı farklıysa reddedilir', function () {
        Http::fake();

        $gateway = BankTestConfig::make(AkbankPosGateway::class, ['verify_hash' => false]);

        expect(fn () => $gateway->verify(new VerifyPaymentData(
            payload: [
                'orderId' => 'ORDER-1',
                'responseCode' => 'VPS-0000',
                'mdStatus' => '1',
                'amount' => '1.00',
                'currencyCode' => '949',
                'installCount' => '1',
                'secureId' => 'SID-1',
                'secureEcomInd' => '02',
                'secureData' => 'SD-1',
                'secureMd' => 'SMD-1',
            ],
            order: ['amount' => 100.00, 'currency' => 'TRY'],
        )))->toThrow(PaymentFailedException::class);

        Http::assertNothingSent();
    });

    it('Akbank POS: order amount ile callback tutarı eşitse provizyon order tutarıyla gider', function () {
        Http::fake([
            'bank.test/*' => Http::response([
                'responseCode' => 'VPS-0000',
                'transaction' => ['rrn' => 'RRN-1'],
            ]),
        ]);

        $gateway = BankTestConfig::make(AkbankPosGateway::class, ['verify_hash' => false]);

        $result = $gateway->verify(new VerifyPaymentData(
            payload: [
                'orderId' => 'ORDER-1',
                'responseCode' => 'VPS-0000',
                'mdStatus' => '1',
                'amount' => '100.00',
                'currencyCode' => '949',
                'installCount' => '1',
                'secureId' => 'SID-1',
                'secureEcomInd' => '02',
                'secureData' => 'SD-1',
                'secureMd' => 'SMD-1',
            ],
            order: ['amount' => 100.00, 'currency' => 'TRY'],
        ));

        expect($result->success)->toBeTrue();
        Http::assertSent(fn ($request) => ($request['transaction']['amount'] ?? null) === '100.00');
    });
});

describe('M8 — Scrubber yeni anahtarlar, sayısal CVV ve ayraçlı PAN maskeleme', function () {
    it('yeni eklenen hassas anahtarları dizi ve gövdede maskeler', function () {
        $scrubber = new SensitiveDataScrubber;

        $scrubbedArray = $scrubber->scrubArray([
            'CvcNumber' => '321',
            'CARDCVV' => '654',
            'cvcNo' => '987',
            'CheckKey' => 'gizli-check-key',
            'SESSIONTOKEN' => 'gizli-session-token',
            'cardToken' => 'gizli-card-token',
            'OrderId' => 'ORDER-1',
        ]);

        expect($scrubbedArray['CvcNumber'])->toBe('[gizlendi]')
            ->and($scrubbedArray['CARDCVV'])->toBe('[gizlendi]')
            ->and($scrubbedArray['cvcNo'])->toBe('[gizlendi]')
            ->and($scrubbedArray['CheckKey'])->toBe('[gizlendi]')
            ->and($scrubbedArray['SESSIONTOKEN'])->toBe('[gizlendi]')
            ->and($scrubbedArray['cardToken'])->toBe('[gizlendi]')
            ->and($scrubbedArray['OrderId'])->toBe('ORDER-1');

        $json = '{"CvcNumber":"321","CARDCVV":"654","cvcNo":"987","CheckKey":"secret1","SESSIONTOKEN":"secret2","cardToken":"secret3","orderId":"ORDER-1"}';
        $scrubbedJson = $scrubber->scrubBody($json);

        expect($scrubbedJson)
            ->not->toContain('321')
            ->not->toContain('654')
            ->not->toContain('987')
            ->not->toContain('secret1')
            ->not->toContain('secret2')
            ->not->toContain('secret3')
            ->toContain('ORDER-1');
    });

    it('JSON içindeki sayısal CVV değerini maskeler', function () {
        $scrubber = new SensitiveDataScrubber;

        $scrubbed = $scrubber->scrubBody('{"cvv":123,"CvcNumber":456,"orderId":"ORDER-1"}');

        expect($scrubbed)
            ->not->toContain('123')
            ->not->toContain('456')
            ->toContain('[gizlendi]')
            ->toContain('ORDER-1');
    });

    it('boşluklu ve tireli kart numaralarını maskeler', function () {
        $scrubber = new SensitiveDataScrubber;

        $spaced = $scrubber->scrubBody('kart: 4155 6501 0041 6111 siparis: ORDER-1');
        $dashed = $scrubber->scrubBody('kart: 4155-6501-0041-6111 siparis: ORDER-1');

        expect($spaced)
            ->not->toContain('4155 6501 0041 6111')
            ->toContain('415565******6111')
            ->toContain('ORDER-1')
            ->and($dashed)
            ->not->toContain('4155-6501-0041-6111')
            ->toContain('415565******6111')
            ->toContain('ORDER-1');
    });
});

describe('Canlı banka dönüş biçimleri regresyonu', function () {
    it('Tosla canlı HashParameters listesiyle gelen dönüşü doğrular', function () {
        Http::fake();

        $gateway = BankTestConfig::make(ToslaGateway::class, [
            'merchant_id' => '1000000494',
            'username' => 'POS_ENT_Test_001',
            'secret_key' => 'POS_ENT_Test_001!*!*',
        ]);

        $payload = [
            'ClientId' => '1000000494',
            'OrderId' => 'TEST-XMIGIWCM42',
            'MdStatus' => '1',
            'ThreeDSessionId' => 'PBD27BF79FCC74434AA09E42D548770D056FC34022525435C8A726520E8549468',
            'BankResponseCode' => '00',
            'BankResponseMessage' => null,
            'RequestStatus' => '1',
            'HashParameters' => 'ClientId,ApiUser,OrderId,MdStatus,BankResponseCode,BankResponseMessage,RequestStatus',
            'Hash' => 'k/59H7yIOeZXMm/SxuA1+81g0lrWqPdE9lXZ2Z6kR+clnCYAey8iUBxJ2UsQD+dBsiuRGl0N+39FUfB5m07tNg==',
        ];

        $result = $gateway->verify(new VerifyPaymentData($payload));

        expect($result->success)->toBeTrue();
        Http::assertNothingSent();
    });

    it('Garanti 3D Pay dönüşünde imzasız model alanı varken order payment_model ile provizyonu atlar', function () {
        $gateway = BankTestConfig::make(GarantiGateway::class);
        $hashParams = 'clientid:oid:authcode:procreturncode:response:mdstatus:cavv:eci:md:rnd:';
        $payload = [
            'clientid' => 'TERMINAL1',
            'oid' => 'ORDER-LIVE-1',
            'orderid' => 'ORDER-LIVE-1',
            'authcode' => '123456',
            'procreturncode' => '00',
            'response' => 'Approved',
            'mdstatus' => '1',
            'cavv' => 'CAVV-1',
            'eci' => '05',
            'md' => 'MD-1',
            'rnd' => 'RND-1',
            'txnamount' => '10000',
            'txncurrencycode' => '949',
            'secure3dsecuritylevel' => '3D_PAY',
            'hashparams' => $hashParams,
        ];
        $values = '';
        foreach (explode(':', $hashParams) as $field) {
            if ($field !== '') {
                $values .= $payload[$field];
            }
        }
        $payload['hash'] = strtoupper(hash('sha512', $values.'SECRETKEY'));

        Http::fake();
        $withOrder = $gateway->verify(new VerifyPaymentData(
            payload: $payload,
            order: ['payment_model' => CreatePaymentData::MODEL_3D_PAY],
        ));

        expect($withOrder->success)->toBeTrue();
        Http::assertNothingSent();
    });

    it('Garanti 3D Pay dönüşünde imzasız model alanı varken order bağlamı yoksa provizyona gider', function () {
        $gateway = BankTestConfig::make(GarantiGateway::class);
        $hashParams = 'clientid:oid:authcode:procreturncode:response:mdstatus:cavv:eci:md:rnd:';
        $payload = [
            'clientid' => 'TERMINAL1',
            'oid' => 'ORDER-LIVE-1',
            'orderid' => 'ORDER-LIVE-1',
            'authcode' => '123456',
            'procreturncode' => '00',
            'response' => 'Approved',
            'mdstatus' => '1',
            'cavv' => 'CAVV-1',
            'eci' => '05',
            'md' => 'MD-1',
            'rnd' => 'RND-1',
            'txnamount' => '10000',
            'txncurrencycode' => '949',
            'secure3dsecuritylevel' => '3D_PAY',
            'hashparams' => $hashParams,
        ];
        $values = '';
        foreach (explode(':', $hashParams) as $field) {
            if ($field !== '') {
                $values .= $payload[$field];
            }
        }
        $payload['hash'] = strtoupper(hash('sha512', $values.'SECRETKEY'));

        Http::fake([
            'bank.test/*' => Http::response(
                '<GVPSResponse><Transaction><Response><Code>00</Code><Message>Approved</Message></Response>'
                .'<RetrefNum>RRN-LIVE-1</RetrefNum></Transaction></GVPSResponse>'
            ),
        ]);
        $withoutOrder = $gateway->verify(new VerifyPaymentData($payload));

        expect($withoutOrder->success)->toBeTrue();
        Http::assertSentCount(1);
    });
});
