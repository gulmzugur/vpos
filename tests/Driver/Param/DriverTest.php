<?php

declare(strict_types=1);

namespace Vpos\Tests\Driver\Param;

use Vpos\Enum\Currency;
use Vpos\Enum\Status;
use Vpos\Failure\Transport as Network;
use Vpos\Http;
use Vpos\Payment\Card;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Payment\Result;
use Vpos\Support\Sign;
use Vpos\Tests\Contract\DriverCase;
use Vpos\Tests\Support\Transport;
use Vpos\Vpos;

final class DriverTest extends DriverCase
{
    private const PAN = '9792000000000001';
    private const CVV = '741';
    private const GUID = '0C13D406-873B-403B-9C09-A5766840D98C';

    private Transport $transport;

    protected function setUp(): void
    {
        $this->transport = new Transport();
    }

    protected function gateway(): Vpos
    {
        return Vpos::make('param', [
            'client' => ['code' => '10738', 'username' => 'Test', 'password' => 'Test'],
            'guid' => self::GUID,
        ], sandbox: true, transport: $this->transport);
    }

    private function payment(string $order = 'S-PARAM-1', bool $secure = true, bool $capture = true): Request
    {
        return new Request(
            order: $order,
            amount: Money::of('149.90', Currency::TRY),
            card: new Card(self::PAN, 12, 2029, self::CVV, 'Test Kullanıcı'),
            redirect: 'https://site.test/odeme/donus',
            secure: $secure,
            capture: $capture,
        );
    }

    private function envelope(string $action, string $fields): Http\Response
    {
        return new Http\Response(
            200,
            '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            . '<' . $action . 'Response xmlns="https://turkpos.com.tr/"><' . $action . 'Result>'
            . $fields
            . '</' . $action . 'Result></' . $action . 'Response></soap:Body></soap:Envelope>',
        );
    }

    private function initialize(): void
    {
        $this->transport->reply($this->envelope(
            'TP_WMD_UCD',
            '<Islem_ID>123456</Islem_ID><UCD_HTML>&lt;form&gt;3DS&lt;/form&gt;</UCD_HTML><Sonuc>1</Sonuc><Sonuc_Str>Basarili</Sonuc_Str>',
        ));
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function notification(Pending $pending, array $overrides = []): array
    {
        $guid = $overrides['islemGUID'] ?? 'ISLEM-GUID-1';
        $md = $overrides['md'] ?? 'MD-TOKEN-1';
        $authentication = $overrides['mdStatus'] ?? '1';
        $order = $overrides['orderId'] ?? $pending->order;

        $hash = Sign::sha1Base64($guid . $md . $authentication . $order . self::GUID);

        return array_merge([
            'islemGUID' => $guid,
            'md' => $md,
            'mdStatus' => $authentication,
            'orderId' => $order,
            'amount' => str_replace('.', ',', $pending->amount->format()),
            'islemHash' => $hash,
        ], $overrides);
    }

    protected function approval(): Result
    {
        $this->initialize();
        $this->transport->reply($this->envelope(
            'TP_WMD_Pay',
            '<Sonuc>1</Sonuc><Dekont_ID>987654</Dekont_ID><Sonuc_Ack>Onaylandi</Sonuc_Ack><Bank_AuthCode>PRM001</Bank_AuthCode>',
        ));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-OK'));
        self::assertTrue($init->redirect());
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame('987654', $result->transaction);
        self::assertSame('PRM001', $result->auth);

        return $result;
    }

    protected function decline(): Result
    {
        $this->initialize();
        $this->transport->reply($this->envelope(
            'TP_WMD_Pay',
            '<Sonuc>-101</Sonuc><Dekont_ID>0</Dekont_ID><Banka_Sonuc_Kod>51</Banka_Sonuc_Kod><Sonuc_Ack>Yetersiz bakiye</Sonuc_Ack>',
        ));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DEC'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function rejection(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-3DF'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, ['mdStatus' => '0']));
    }

    protected function forgery(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-FORGED'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);
        $cb['islemHash'] = 'SAHTE_HASH=';

        return $vpos->complete($init->pending, $cb);
    }

    protected function tampering(): Result
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TAMPER'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending, ['amount' => '1,00']));
    }

    protected function duplicate(): array
    {
        $this->initialize();
        $this->transport->reply($this->envelope(
            'TP_WMD_Pay',
            '<Sonuc>1</Sonuc><Dekont_ID>987655</Dekont_ID><Sonuc_Ack>Onaylandi</Sonuc_Ack>',
        ));
        $this->transport->reply($this->envelope(
            'TP_WMD_Pay',
            '<Sonuc>-100</Sonuc><Dekont_ID>0</Dekont_ID><Sonuc_Ack>Tekrar eden islem</Sonuc_Ack>',
        ));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-DUP'));
        self::assertNotNull($init->pending);

        $cb = $this->notification($init->pending);

        return [
            $vpos->complete($init->pending, $cb),
            $vpos->complete($init->pending, $cb),
        ];
    }

    protected function timeout(): Result
    {
        $this->initialize();
        $this->transport->fail(new Network('Zaman aşımı', timeout: true, sent: true));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-TO'));
        self::assertNotNull($init->pending);

        $result = $vpos->complete($init->pending, $this->notification($init->pending));
        self::assertSame(2, $this->transport->count());

        return $result;
    }

    protected function unmapped(): Result
    {
        $this->initialize();
        $this->transport->reply($this->envelope(
            'TP_WMD_Pay',
            '<Sonuc>-999</Sonuc><Dekont_ID>0</Dekont_ID><Banka_Sonuc_Kod>888</Banka_Sonuc_Kod><Sonuc_Ack>Bilinmeyen kod</Sonuc_Ack>',
        ));

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-UNMAP'));
        self::assertNotNull($init->pending);

        return $vpos->complete($init->pending, $this->notification($init->pending));
    }

    protected function secrets(): array
    {
        $this->initialize();

        $vpos = $this->gateway();
        $init = $vpos->pay($this->payment('S-SEC'));
        self::assertNotNull($init->pending);

        return [
            'pending' => $init->pending->array(),
            'pan' => self::PAN,
            'cvv' => self::CVV,
        ];
    }

    public function testNon3DCaptureCancelRefundAndQuery(): void
    {
        $this->transport->reply($this->envelope(
            'TP_WMD_UCD',
            '<Islem_ID>555</Islem_ID><UCD_HTML>NONSECURE</UCD_HTML><Sonuc>1</Sonuc><Sonuc_Str>OK</Sonuc_Str>',
        ));
        $this->transport->reply($this->envelope(
            'TP_Islem_Odeme_OnProv_Kapa',
            '<Sonuc>1</Sonuc><Dekont_ID>777</Dekont_ID><Sonuc_Str>Kapandi</Sonuc_Str>',
        ));
        $this->transport->reply($this->envelope(
            'TP_Islem_Iptal_Iade_Kismi2',
            '<Sonuc>1</Sonuc><Sonuc_Str>Iptal</Sonuc_Str>',
        ));
        $this->transport->reply($this->envelope(
            'TP_Islem_Iptal_Iade_Kismi2',
            '<Sonuc>1</Sonuc><Sonuc_Str>Iade</Sonuc_Str>',
        ));
        $this->transport->reply($this->envelope(
            'TP_Islem_Sorgulama4',
            '<Sonuc>1</Sonuc><Durum>OK</Durum><Dekont_ID>777</Dekont_ID>',
        ));

        $vpos = $this->gateway();
        self::assertTrue($vpos->pay($this->payment('S-NS', secure: false))->paid());
        self::assertSame(Status::PAID, $vpos->capture('S-CAP', Money::of('149.90', Currency::TRY))->status);
        self::assertSame(Status::CANCELLED, $vpos->cancel('S-CAN', Money::of('149.90', Currency::TRY))->status);
        self::assertSame(Status::REFUNDED, $vpos->refund('S-REF', Money::of('50.00', Currency::TRY))->status);
        self::assertSame(Status::PAID, $vpos->query('S-Q')->status);
    }
}
