<?php

declare(strict_types=1);

namespace Vpos\Driver;

use Vpos\Config\Manifest;
use Vpos\Contract;
use Vpos\Failure\Config;

/**
 * Binds a provider identifier to its driver and configuration.
 *
 * @phpstan-type Settings array{
 *     driver?: class-string<Contract\Driver>,
 *     name?: string,
 *     live?: array<string, string>,
 *     test?: array<string, string>,
 *     options?: array<string, mixed>
 * }
 * @phpstan-type Definition array{
 *     driver: class-string<Contract\Driver>,
 *     name: string,
 *     live?: array<string, string>,
 *     test?: array<string, string>,
 *     options?: array<string, mixed>
 * }
 */
final class Provider
{
    /** @var array<string, Definition> */
    private static array $extensions = [];

    /** @var Definition */
    public readonly array $definition;

    public readonly Manifest $manifest;

    /**
     * Resolve the selected driver and its requirements.
     *
     * @throws Config If the provider is unknown.
     */
    public function __construct(public readonly string $id)
    {
        $this->definition = self::$extensions[$id] ?? self::BUILTIN[$id]
            ?? throw new Config(sprintf('Tanımsız ödeme sağlayıcısı: "%s".', $id));
        $this->manifest = $this->definition['driver']::manifest();
    }

    /**
     * Build the selected driver with validated credentials.
     *
     * @param array<string, mixed> $credentials
     * @throws Config If required settings are missing or invalid.
     */
    public function driver(
        #[\SensitiveParameter] array $credentials,
        bool                         $sandbox,
        Contract\Transport           $transport,
    ): Contract\Driver
    {
        $this->manifest->validate($credentials);
        $class = $this->definition['driver'];

        if ($class === Fake::class) {
            return new Fake($this->id);
        }

        return new $class($credentials, $this->definition, $sandbox, $transport, $this->id);
    }

    /**
     * List providers with application overrides applied.
     *
     * @return array<string, Definition>
     */
    public static function all(): array
    {
        return array_replace(self::BUILTIN, self::$extensions);
    }

    /**
     * Register a provider or override an existing entry.
     *
     * @param class-string<Contract\Driver> $driver
     * @param Settings $settings
     * @throws Config If the identifier or driver is invalid.
     */
    public static function extend(string $provider, string $driver, array $settings = []): void
    {
        if (trim($provider) === '') {
            throw new Config('Sağlayıcı anahtarı boş olamaz.');
        }

        if (!is_subclass_of($driver, Contract\Driver::class)) {
            throw new Config(sprintf('"%s" sınıfı %s arayüzünü uygulamalıdır.', $driver, Contract\Driver::class));
        }

        self::$extensions[$provider] = [
                'driver' => $driver,
                'name' => $settings['name'] ?? $provider,
            ] + array_intersect_key($settings, ['live' => true, 'test' => true, 'options' => true]);
    }

    /** Restore the built-in provider catalog. */
    public static function reset(): void
    {
        self::$extensions = [];
    }

    /** @var array<string, Definition> */
    private const array BUILTIN = [
        // Nestpay (Asseco / Payten EST v3) ailesi
        'isbank' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'İş Bankası',
            'live' => [
                'api' => 'https://sanalpos.isbank.com.tr/fim/api',
                '3d' => 'https://sanalpos.isbank.com.tr/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://istest.asseco-see.com.tr/fim/api',
                '3d' => 'https://istest.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],
        'halkbank' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'Halkbank',
            'live' => [
                'api' => 'https://sanalpos.halkbank.com.tr/fim/api',
                '3d' => 'https://sanalpos.halkbank.com.tr/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://entegrasyon.asseco-see.com.tr/fim/api',
                '3d' => 'https://entegrasyon.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],
        'ziraat-nestpay' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'Ziraat Bankası (Nestpay)',
            'live' => [
                'api' => 'https://sanalpos2.ziraatbank.com.tr/fim/api',
                '3d' => 'https://sanalpos2.ziraatbank.com.tr/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://torus-stage-ziraat.asseco-see.com.tr/fim/api',
                '3d' => 'https://torus-stage-ziraat.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],
        'teb' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'TEB',
            'live' => [
                'api' => 'https://sanalpos.teb.com.tr/fim/api',
                '3d' => 'https://sanalpos.teb.com.tr/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://entegrasyon.asseco-see.com.tr/fim/api',
                '3d' => 'https://entegrasyon.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],
        'sekerbank' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'Şekerbank',
            'live' => [
                'api' => 'https://sanalpos.sekerbank.com.tr/fim/api',
                '3d' => 'https://sanalpos.sekerbank.com.tr/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://entegrasyon.asseco-see.com.tr/fim/api',
                '3d' => 'https://entegrasyon.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],
        'ing' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'ING Bank',
            'live' => [
                'api' => 'https://sanalpos.ingbank.com.tr/fim/api',
                '3d' => 'https://sanalpos.ingbank.com.tr/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://entegrasyon.asseco-see.com.tr/fim/api',
                '3d' => 'https://entegrasyon.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],
        'anadolubank' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'Anadolubank',
            'live' => [
                'api' => 'https://anadolusanalpos.est.com.tr/fim/api',
                '3d' => 'https://anadolusanalpos.est.com.tr/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://entegrasyon.asseco-see.com.tr/fim/api',
                '3d' => 'https://entegrasyon.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],
        'alternatifbank' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'Alternatif Bank',
            'live' => [
                'api' => 'https://sanalpos.alternatifbank.com.tr/fim/api',
                '3d' => 'https://sanalpos.alternatifbank.com.tr/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://entegrasyon.asseco-see.com.tr/fim/api',
                '3d' => 'https://entegrasyon.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],
        'turkiyefinans' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'Türkiye Finans',
            'live' => [
                'api' => 'https://sanalpos.turkiyefinans.com.tr/fim/api',
                '3d' => 'https://sanalpos.turkiyefinans.com.tr/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://entegrasyon.asseco-see.com.tr/fim/api',
                '3d' => 'https://entegrasyon.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],
        'cardplus' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'Cardplus',
            'live' => [
                'api' => 'https://sanalpos.card-plus.net/fim/api',
                '3d' => 'https://sanalpos.card-plus.net/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://entegrasyon.asseco-see.com.tr/fim/api',
                '3d' => 'https://entegrasyon.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],
        'akbank-nestpay' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'Akbank (Nestpay)',
            'live' => [
                'api' => 'https://www.sanalakpos.com/fim/api',
                '3d' => 'https://www.sanalakpos.com/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://entegrasyon.asseco-see.com.tr/fim/api',
                '3d' => 'https://entegrasyon.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],
        'qnb-nestpay' => [
            'driver' => Nestpay\Driver::class,
            'name' => 'QNB Finansbank (Nestpay)',
            'live' => [
                'api' => 'https://www.fbwebpos.com/fim/api',
                '3d' => 'https://www.fbwebpos.com/fim/est3Dgate',
            ],
            'test' => [
                'api' => 'https://entegrasyon.asseco-see.com.tr/fim/api',
                '3d' => 'https://entegrasyon.asseco-see.com.tr/fim/est3Dgate',
            ],
        ],

        // Garanti BBVA (GVPS v512)
        'garanti' => [
            'driver' => Garanti\Driver::class,
            'name' => 'Garanti BBVA',
            'live' => [
                'api' => 'https://sanalposprov.garanti.com.tr/VPServlet',
                '3d' => 'https://sanalposprov.garanti.com.tr/servlet/gt3dengine',
            ],
            'test' => [
                'api' => 'https://sanalposprovtest.garantibbva.com.tr/VPServlet',
                '3d' => 'https://sanalposprovtest.garantibbva.com.tr/servlet/gt3dengine',
            ],
        ],

        // iyzico (IYZWSv2)
        'iyzico' => [
            'driver' => Iyzico\Driver::class,
            'name' => 'iyzico',
            'live' => [
                'api' => 'https://api.iyzipay.com',
            ],
            'test' => [
                'api' => 'https://sandbox-api.iyzipay.com',
            ],
        ],

        // Akbank (Yeni Sanal POS API)
        'akbank' => [
            'driver' => Akbank\Driver::class,
            'name' => 'Akbank',
            'live' => [
                'api' => 'https://api.akbank.com/api/v1/payment/virtualpos',
                '3d' => 'https://virtualpospaymentgateway.akbank.com/securepay',
                'hosted' => 'https://virtualpospaymentgateway.akbank.com/payhosting',
            ],
            'test' => [
                'api' => 'https://apipre.akbank.com/api/v1/payment/virtualpos',
                '3d' => 'https://virtualpospaymentgatewaypre.akbank.com/securepay',
                'hosted' => 'https://virtualpospaymentgatewaypre.akbank.com/payhosting',
            ],
        ],

        // Yapı Kredi (PosNet)
        'yapikredi' => [
            'driver' => PosNet\Driver::class,
            'name' => 'Yapı Kredi',
            'live' => [
                'api' => 'https://posnet.yapikredi.com.tr/PosnetWebService/XML',
                '3d' => 'https://posnet.yapikredi.com.tr/3DSWebService/YKBPaymentService',
            ],
            'test' => [
                'api' => 'https://setmpos.ykb.com/PosnetWebService/XML',
                '3d' => 'https://setmpos.ykb.com/3DSWebService/YKBPaymentService',
            ],
        ],

        // Albaraka Türk (PosNet V1)
        'albaraka' => [
            'driver' => PosNetV1\Driver::class,
            'name' => 'Albaraka Türk',
            'live' => [
                'api' => 'https://epos.albarakaturk.com.tr/ALBMerchantService/MerchantJSONAPI.svc',
                '3d' => 'https://epos.albarakaturk.com.tr/ALBSecurePaymentUI/SecureProcess/SecureVerification.aspx',
            ],
            'test' => [
                'api' => 'https://epostest.albarakaturk.com.tr/ALBMerchantService/MerchantJSONAPI.svc',
                '3d' => 'https://epostest.albarakaturk.com.tr/ALBSecurePaymentUI/SecureProcess/SecureVerification.aspx',
            ],
        ],

        // PayFor ailesi (QNB Finansbank, Ziraat Katılım)
        'qnb' => [
            'driver' => PayFor\Driver::class,
            'name' => 'QNB Finansbank (PayFor)',
            'live' => [
                'api' => 'https://vpos.qnb.com.tr/Gateway/XMLGate.aspx',
                '3d' => 'https://vpos.qnb.com.tr/Gateway/Default.aspx',
                'hosted' => 'https://vpos.qnb.com.tr/Gateway/3DHost.aspx',
            ],
            'test' => [
                'api' => 'https://vpostest.qnb.com.tr/Gateway/XMLGate.aspx',
                '3d' => 'https://vpostest.qnb.com.tr/Gateway/Default.aspx',
                'hosted' => 'https://vpostest.qnb.com.tr/Gateway/3DHost.aspx',
            ],
            'options' => ['member' => '5'],
        ],
        'ziraat-katilim' => [
            'driver' => PayFor\Driver::class,
            'name' => 'Ziraat Katılım (PayFor)',
            'live' => [
                'api' => 'https://vpos.ziraatkatilim.com.tr/Mpi/XMLGate.aspx',
                '3d' => 'https://vpos.ziraatkatilim.com.tr/Mpi/Default.aspx',
                'hosted' => 'https://vpos.ziraatkatilim.com.tr/Mpi/3Dhost.aspx',
            ],
            'test' => [
                'api' => 'https://payfortestziraatkatilim.cordisnetwork.com/Mpi/XMLGate.aspx',
                '3d' => 'https://payfortestziraatkatilim.cordisnetwork.com/Mpi/Default.aspx',
                'hosted' => 'https://payfortestziraatkatilim.cordisnetwork.com/Mpi/3DHost.aspx',
            ],
            'options' => ['member' => '12'],
        ],

        // VakıfBank Standart API (apigw) & PayFlex V4 (Ziraat)
        'vakifbank' => [
            'driver' => PayFlex\Driver::class,
            'name' => 'VakıfBank (Standart API)',
            'live' => [
                'api' => 'https://apigw.vakifbank.com.tr:8443/virtualPos/Vposreq',
                '3d' => 'https://inbound.apigateway.vakifbank.com.tr:8443/threeDGateway/Enrollment',
                'query' => 'https://onlineodeme.vakifbank.com.tr:4443/UIService/Search.aspx',
            ],
            'test' => [
                'api' => 'https://apiportalprep.vakifbank.com.tr:8443/virtualPos/Vposreq',
                '3d' => 'https://inbound.apigatewaytest.vakifbank.com.tr:8443/threeDGateway/Enrollment',
                'query' => 'https://onlineodemetest.vakifbank.com.tr:4443/UIService/Search.aspx',
            ],
        ],
        'ziraat-payflex' => [
            'driver' => PayFlex\Driver::class,
            'name' => 'Ziraat Bankası (PayFlex V4)',
            'live' => [
                'api' => 'https://sanalpos.ziraatbank.com.tr/v4/v3/Vposreq.aspx',
                '3d' => 'https://mpi.ziraatbank.com.tr/Enrollment.aspx',
                'query' => 'https://sanalpos.ziraatbank.com.tr/v4/UIWebService/Search.aspx',
            ],
            'test' => [
                'api' => 'https://preprod.payflex.com.tr/Ziraatbank/VposWeb/v3/Vposreq.aspx',
                '3d' => 'https://preprod.payflex.com.tr/ZiraatBank/MpiWeb/MPI_Enrollment.aspx',
                'query' => 'https://sanalpos.ziraatbank.com.tr/v4/UIWebService/Search.aspx',
            ],
        ],

        // DenizBank (InterPOS)
        'denizbank' => [
            'driver' => InterPos\Driver::class,
            'name' => 'DenizBank (InterPOS)',
            'live' => [
                'api' => 'https://inter-vpos.com.tr/mpi/Default.aspx',
                '3d' => 'https://inter-vpos.com.tr/mpi/Default.aspx',
                'hosted' => 'https://inter-vpos.com.tr/mpi/3DHost.aspx',
            ],
            'test' => [
                'api' => 'https://test.inter-vpos.com.tr/mpi/Default.aspx',
                '3d' => 'https://test.inter-vpos.com.tr/mpi/Default.aspx',
                'hosted' => 'https://test.inter-vpos.com.tr/mpi/3DHost.aspx',
            ],
        ],

        // Kuveyt Türk (BOA)
        'kuveytturk' => [
            'driver' => KuveytTurk\Driver::class,
            'name' => 'Kuveyt Türk',
            'live' => [
                'api' => 'https://sanalpos.kuveytturk.com.tr/ServiceGateWay/Home',
                'query' => 'https://boa.kuveytturk.com.tr/BOA.Integration.WCFService/BOA.Integration.VirtualPos/VirtualPosService.svc/Basic',
            ],
            'test' => [
                'api' => 'https://boatest.kuveytturk.com.tr/boa.virtualpos.services/Home',
                'query' => 'https://boatest.kuveytturk.com.tr/BOA.Integration.WCFService/BOA.Integration.VirtualPos/VirtualPosService.svc/Basic',
            ],
        ],

        // Vakıf Katılım (BOA)
        'vakif-katilim' => [
            'driver' => VakifKatilim\Driver::class,
            'name' => 'Vakıf Katılım',
            'live' => [
                'api' => 'https://boa.vakifkatilim.com.tr/VirtualPOS.Gateway/Home',
            ],
            'test' => [
                'api' => 'https://boa.vakifkatilim.com.tr/VirtualPOS.Gateway/Home',
            ],
        ],

        // CCPayment ailesi (7 ödeme kuruluşu)
        'sipay' => [
            'driver' => CcPayment\Driver::class,
            'name' => 'Sipay',
            'live' => ['api' => 'https://app.sipay.com.tr/ccpayment'],
            'test' => ['api' => 'https://provisioning.sipay.com.tr/ccpayment'],
            'options' => ['confirmation' => false],
        ],
        'qnbpay' => [
            'driver' => CcPayment\Driver::class,
            'name' => 'QNBpay',
            'live' => ['api' => 'https://portal.qnbpay.com.tr/ccpayment'],
            'test' => ['api' => 'https://test.qnbpay.com.tr/ccpayment'],
        ],
        'halkode' => [
            'driver' => CcPayment\Driver::class,
            'name' => 'HalkÖde',
            'live' => ['api' => 'https://app.halkode.com.tr/ccpayment'],
            'test' => ['api' => 'https://testapp.halkode.com.tr/ccpayment'],
        ],
        'vepara' => [
            'driver' => CcPayment\Driver::class,
            'name' => 'Vepara',
            'live' => ['api' => 'https://app.vepara.com.tr/ccpayment'],
            'test' => ['api' => 'https://test.vepara.com.tr/ccpayment'],
        ],
        'paybull' => [
            'driver' => CcPayment\Driver::class,
            'name' => 'PayBull',
            'live' => ['api' => 'https://app.paybull.com/ccpayment'],
            'test' => ['api' => 'https://test.paybull.com/ccpayment'],
        ],
        'parolapara' => [
            'driver' => CcPayment\Driver::class,
            'name' => 'Parolapara',
            'live' => ['api' => 'https://ccpayment.parolapara.com/ccpayment'],
            'test' => ['api' => 'https://testccpayment.parolapara.com/ccpayment'],
        ],
        'iqmoney' => [
            'driver' => CcPayment\Driver::class,
            'name' => 'IQmoney',
            'live' => ['api' => 'https://app.iqmoneytr.com/ccpayment'],
            'test' => ['api' => 'https://provisioning.iqmoneytr.com/ccpayment'],
        ],

        // MSU ailesi (Payten, Paratika, ZiraatPay, VakıfPayS)
        'payten' => [
            'driver' => Msu\Driver::class,
            'name' => 'Payten (MSU)',
            'live' => ['api' => 'https://merchantsafeunipay.com/msu/api/v2'],
            'test' => ['api' => 'https://entegrasyon.asseco-see.com.tr/msu/api/v2'],
        ],
        'paratika' => [
            'driver' => Msu\Driver::class,
            'name' => 'Paratika',
            'live' => ['api' => 'https://vpos.paratika.com.tr/paratika/api/v2'],
            'test' => ['api' => 'https://entegrasyon.paratika.com.tr/paratika/api/v2'],
        ],
        'ziraatpay' => [
            'driver' => Msu\Driver::class,
            'name' => 'ZiraatPay',
            'live' => ['api' => 'https://vpos.ziraatpay.com.tr/ziraatpay/api/v2'],
            'test' => ['api' => 'https://test.ziraatpay.com.tr/ziraatpay/api/v2'],
        ],
        'vakifpays' => [
            'driver' => Msu\Driver::class,
            'name' => 'VakıfPayS',
            'live' => ['api' => 'https://pos.vakifpays.com.tr/vakifpays/api/v2'],
            'test' => ['api' => 'https://testpos.vakifpays.com.tr/vakifpays/api/v2'],
        ],

        // PayTR
        'paytr' => [
            'driver' => PayTr\Driver::class,
            'name' => 'PayTR',
            'live' => [
                'api' => 'https://www.paytr.com',
                '3d' => 'https://www.paytr.com/odeme',
                'hosted' => 'https://www.paytr.com/odeme/guvenli',
            ],
            'test' => [
                'api' => 'https://www.paytr.com',
                '3d' => 'https://www.paytr.com/odeme',
                'hosted' => 'https://www.paytr.com/odeme/guvenli',
            ],
        ],

        // Param (TURK Elektronik Para A.Ş.)
        'param' => [
            'driver' => Param\Driver::class,
            'name' => 'Param',
            'live' => ['api' => 'https://posws.param.com.tr/turkpos.ws/service_turkpos_prod.asmx'],
            'test' => ['api' => 'https://testposws.param.com.tr/turkpos.ws/service_turkpos_prod.asmx'],
        ],

        // Tosla (AKÖde)
        'tosla' => [
            'driver' => Tosla\Driver::class,
            'name' => 'Tosla (AKÖde)',
            'live' => [
                'api' => 'https://entegrasyon.tosla.com/api/Payment',
                '3d' => 'https://entegrasyon.tosla.com/api/Payment/ProcessCardForm',
                'hosted' => 'https://entegrasyon.tosla.com/api/Payment/threeDSecure',
            ],
            'test' => [
                'api' => 'https://prepentegrasyon.tosla.com/api/Payment',
                '3d' => 'https://prepentegrasyon.tosla.com/api/Payment/ProcessCardForm',
                'hosted' => 'https://prepentegrasyon.tosla.com/api/Payment/threeDSecure',
            ],
        ],

        // Moka United
        'moka' => [
            'driver' => Moka\Driver::class,
            'name' => 'Moka United',
            'live' => ['api' => 'https://service.moka.com'],
            'test' => ['api' => 'https://service.refmoka.com'],
        ],

        // Ahlpay (Ahlatcı Ödeme)
        'ahlpay' => [
            'driver' => Ahlpay\Driver::class,
            'name' => 'Ahlpay',
            'live' => ['api' => 'https://ahlsanalpos.ahlpay.com.tr'],
            'test' => ['api' => 'https://testahlsanalpos.ahlpay.com.tr'],
        ],

        // Paynkolay (N Kolay Ödeme)
        'paynkolay' => [
            'driver' => Paynkolay\Driver::class,
            'name' => 'Paynkolay',
            'live' => ['api' => 'https://paynkolay.nkolayislem.com.tr'],
            'test' => ['api' => 'https://paynkolaytest.nkolayislem.com.tr'],
        ],

        // Paynet
        'paynet' => [
            'driver' => Paynet\Driver::class,
            'name' => 'Paynet',
            'live' => ['api' => 'https://api.paynet.com.tr'],
            'test' => ['api' => 'https://pts-api.paynet.com.tr'],
        ],

        // Tami (Garanti BBVA)
        'tami' => [
            'driver' => Tami\Driver::class,
            'name' => 'Tami',
            'live' => ['api' => 'https://paymentapi.tami.com.tr'],
            'test' => ['api' => 'https://sandbox-paymentapi.tami.com.tr'],
        ],

        // Craftgate
        'craftgate' => [
            'driver' => Craftgate\Driver::class,
            'name' => 'Craftgate',
            'live' => ['api' => 'https://api.craftgate.io'],
            'test' => ['api' => 'https://sandbox-api.craftgate.io'],
        ],

        // Lidio
        'lidio' => [
            'driver' => Lidio\Driver::class,
            'name' => 'Lidio',
            'live' => ['api' => 'https://api.lidio.com/api'],
            'test' => ['api' => 'https://test.lidio.com/api'],
        ],

        // Havale / EFT (sağlayıcı bağımsız)
        'havale' => [
            'driver' => Havale\Driver::class,
            'name' => 'Havale / EFT',
        ],
    ];
}
