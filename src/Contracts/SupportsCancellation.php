<?php

declare(strict_types=1);

namespace Voxyfy\AnadoluPay\Contracts;

use Voxyfy\AnadoluPay\DTO\RefundPaymentData;
use Voxyfy\AnadoluPay\DTO\RefundResponse;

/**
 * İşlem İptali Yapabilen Driver
 *
 * İptal ile iade farklı işlemlerdir. İptal yalnızca **gün sonu
 * kapanmadan önce** yapılabilir, işlemi hiç olmamış gibi siler ve
 * genellikle komisyon alınmaz. Gün sonundan sonra tek seçenek iadedir.
 *
 * Bu yüzden iptal edilebilir bir işlem için iade kullanmak satıcıya
 * gereksiz komisyon maliyeti çıkarır.
 *
 * Her sağlayıcı iptal sunmaz. Örneğin PayTR yalnızca iade destekler.
 * Yeteneği `instanceof` ile kontrol edin.
 */
interface SupportsCancellation
{
    /**
     * Gün sonu öncesi işlemi iptal eder.
     *
     * Bazı bankalar iptali sipariş numarasıyla değil kendi işlem
     * referanslarıyla eşler. Bu referansı `metadata` ile geçin.
     */
    public function cancel(RefundPaymentData $data): RefundResponse;
}
