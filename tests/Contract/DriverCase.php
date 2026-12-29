<?php

declare(strict_types=1);

namespace Vpos\Tests\Contract;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Vpos\Enum\Code;
use Vpos\Enum\Status;
use Vpos\Payment\Result;
use Vpos\Vpos;

/**
 * Her sanal POS sürücüsünün geçmesi gereken ortak sözleşme testleri.
 *
 * Zorunlu senaryolar
 * - Manifest tutarlılığı
 * - Onay (Paid) ve Pending içinde kart verisi olmaması
 * - Açık ret (Declined) + eşlenmiş Code
 * - 3D doğrulama hatası (Failed + ThreeDSFailed)
 * - Sahte imza (Failed + InvalidSignature)
 * - Değiştirilmiş tutar (Failed + InvalidSignature)
 * - Tekrar eden dönüş (ikinci kez Paid olmaz)
 * - Zaman aşımı / kopma (Unknown, otomatik tekrar yok)
 * - Bilinmeyen / eşlenmemiş hata kodu (Declined + Unmapped, ham kod korunur)
 */
abstract class DriverCase extends TestCase
{
    abstract protected function gateway(): Vpos;

    abstract protected function approval(): Result;

    abstract protected function decline(): Result;

    abstract protected function rejection(): Result;

    abstract protected function forgery(): Result;

    abstract protected function tampering(): Result;

    /**
     * @return array{0: Result, 1: Result}
     */
    abstract protected function duplicate(): array;

    abstract protected function timeout(): Result;

    abstract protected function unmapped(): Result;

    /**
     * 3D akışında dönen Pending'ın kart numarası veya CVV içermediğini doğrular.
     *
     * @return array{pending: array<string, mixed>, pan: string, cvv: string}
     */
    abstract protected function secrets(): array;

    public function testManifestIsWellFormed(): void
    {
        $manifest = $this->gateway()->manifest();

        self::assertNotSame('', $manifest->driver);
        self::assertNotEmpty($manifest->capabilities);
        self::assertNotEmpty($manifest->currencies);
    }

    public function testApprovalReturnsPaid(): void
    {
        $result = $this->approval();

        self::assertTrue($result->paid());
        self::assertSame(Status::PAID, $result->status);
        self::assertNotSame('', $result->order);
        self::assertNull($result->error);
    }

    public function testDeclinedReturnsDeclinedWithMappedError(): void
    {
        $result = $this->decline();

        self::assertTrue($result->declined());
        self::assertNotNull($result->error);
        self::assertNotSame(Code::UNMAPPED, $result->error->code);
        self::assertNotSame('', $result->error->message);
        self::assertNotNull($result->error->remote);
    }

    public function testThreeDSFailureReturnsFailedThreeDSFailed(): void
    {
        $result = $this->rejection();

        self::assertTrue($result->failed());
        self::assertNotNull($result->error);
        self::assertSame(Code::THREEDS, $result->error->code);
    }

    #[Group('security')]
    public function testForgedSignatureIsRejected(): void
    {
        $result = $this->forgery();

        self::assertTrue($result->failed());
        self::assertNotNull($result->error);
        self::assertSame(Code::SIGNATURE, $result->error->code);
    }

    #[Group('security')]
    public function testTamperedAmountIsRejected(): void
    {
        $result = $this->tampering();

        self::assertTrue($result->failed());
        self::assertNotNull($result->error);
        self::assertSame(Code::SIGNATURE, $result->error->code);
    }

    #[Group('security')]
    public function testDuplicateCallbackDoesNotApproveTwice(): void
    {
        [$first, $second] = $this->duplicate();

        self::assertTrue($first->paid());
        self::assertFalse($second->paid());
    }

    #[Group('security')]
    public function testTimeoutReturnsUnknown(): void
    {
        $result = $this->timeout();

        self::assertTrue($result->unknown());
        self::assertSame(Status::UNKNOWN, $result->status);
    }

    public function testUnmappedErrorCodeReturnsDeclinedWithRawCode(): void
    {
        $result = $this->unmapped();

        self::assertTrue($result->declined());
        self::assertNotNull($result->error);
        self::assertSame(Code::UNMAPPED, $result->error->code);
        self::assertNotNull($result->error->remote);
        self::assertNotSame('', $result->error->remote);
    }

    #[Group('security')]
    public function testPendingPaymentNeverContainsPanOrCvv(): void
    {
        $captured = $this->secrets();
        $serialized = json_encode($captured['pending'], JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString($captured['pan'], $serialized);
        self::assertStringNotContainsString($captured['cvv'], $serialized);
    }
}
