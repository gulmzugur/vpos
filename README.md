# VPOS • PHP Sanal POS Entegrasyonu

**VPOS**, Türkiye’deki bankaların sanal POS sistemleri ve ödeme kuruluşları üzerinden kartla tahsilat almanızı sağlayan açık kaynaklı bir PHP kütüphanesidir. Aynı uygulamada birden fazla bankayla çalışabilir, taksit seçeneklerini gösterebilir, ödemeleri sorgulayabilir ve iade yapabilirsiniz.

VPOS, **19 banka için 22 sanal POS bağlantısı** sunar. Cardplus ve ödeme platformlarının sunduğu 23 seçenekle birlikte toplam **45 kartlı ödeme entegrasyonu** bulunur. Havale ve EFT ile gelen ödemeleri de siparişlerinizle eşleştirebilirsiniz.

[GitHub · gulmzugur/vpos](https://github.com/gulmzugur/vpos) · [Packagist · squirtle/vpos](https://packagist.org/packages/squirtle/vpos)

[Bankalar](#bankalar) · [Ödeme platformları](#ödeme-platformları-ve-cardplus) · [Kurulum](#kurulum) · [Kullanım](#kullanım) · [Sağlayıcılar](#sağlayıcılar-kurulum-alanları-ve-örnekler) · [Mimari](#mimari) · [Örnekler](#örnekler) · [Testler](#testler) · [Katkı](#katkıda-bulunma) · [Lisans](#lisans)

## Bankalar

Kurulum alanlarını görmek için sürücü adına tıklayın. Yanındaki kodu `Vpos::make()` metodunun ilk parametresi olarak kullanın. Örneğin İş Bankası için bu kod `isbank` olur.

Akbank, QNB ve Ziraat Bankası iki farklı altyapıyla çalışır. Bankanızın size verdiği sanal POS bilgilerine uygun olanı seçin.

| Banka | Sürücü ve sağlayıcı kodu |
| --- | --- |
| Akbank | [Akbank API](#driver-akbank) `akbank` · [Nestpay](#driver-nestpay) `akbank-nestpay` |
| Albaraka Türk | [PosNet V1](#driver-posnet_v1) `albaraka` |
| Alternatif Bank | [Nestpay](#driver-nestpay) `alternatifbank` |
| Anadolubank | [Nestpay](#driver-nestpay) `anadolubank` |
| DenizBank | [InterPOS](#driver-interpos) `denizbank` |
| Garanti BBVA | [Garanti](#driver-garanti) `garanti` |
| Halkbank | [Nestpay](#driver-nestpay) `halkbank` |
| ING Bank | [Nestpay](#driver-nestpay) `ing` |
| İş Bankası | [Nestpay](#driver-nestpay) `isbank` |
| Kuveyt Türk | [KuveytTurk](#driver-kuveytturk) `kuveytturk` |
| QNB Finansbank | [PayFor](#driver-payfor) `qnb` · [Nestpay](#driver-nestpay) `qnb-nestpay` |
| Şekerbank | [Nestpay](#driver-nestpay) `sekerbank` |
| TEB | [Nestpay](#driver-nestpay) `teb` |
| Türkiye Finans | [Nestpay](#driver-nestpay) `turkiyefinans` |
| VakıfBank | [PayFlex (Standart API)](#driver-payflex) `vakifbank` |
| Vakıf Katılım | [VakifKatilim](#driver-vakif_katilim) `vakif-katilim` |
| Yapı Kredi | [PosNet](#driver-posnet) `yapikredi` |
| Ziraat Bankası | [Nestpay](#driver-nestpay) `ziraat-nestpay` · [PayFlex V4](#driver-payflex) `ziraat-payflex` |
| Ziraat Katılım | [PayFor](#driver-payfor) `ziraat-katilim` |

## Ödeme platformları ve Cardplus

| Sağlayıcı | Sürücü ve sağlayıcı kodu |
| --- | --- |
| Ahlpay | [Ahlpay](#driver-ahlpay) `ahlpay` |
| Cardplus | [Nestpay](#driver-nestpay) `cardplus` |
| Craftgate | [Craftgate](#driver-craftgate) `craftgate` |
| HalkÖde | [CCPayment](#driver-ccpayment) `halkode` |
| IQmoney | [CCPayment](#driver-ccpayment) `iqmoney` |
| iyzico | [iyzico](#driver-iyzico) `iyzico` |
| Lidio | [Lidio](#driver-lidio) `lidio` |
| Moka United | [Moka](#driver-moka) `moka` |
| Param | [Param](#driver-param) `param` |
| Paratika | [MSU](#driver-msu) `paratika` |
| Parolapara | [CCPayment](#driver-ccpayment) `parolapara` |
| PayBull | [CCPayment](#driver-ccpayment) `paybull` |
| Paynet | [Paynet](#driver-paynet) `paynet` |
| Paynkolay | [Paynkolay](#driver-paynkolay) `paynkolay` |
| Payten | [MSU](#driver-msu) `payten` |
| PayTR | [PayTR](#driver-paytr) `paytr` |
| QNBpay | [CCPayment](#driver-ccpayment) `qnbpay` |
| Sipay | [CCPayment](#driver-ccpayment) `sipay` |
| Tami | [Tami](#driver-tami) `tami` |
| Tosla (AKÖde) | [Tosla](#driver-tosla) `tosla` |
| VakıfPayS | [MSU](#driver-msu) `vakifpays` |
| Vepara | [CCPayment](#driver-ccpayment) `vepara` |
| ZiraatPay | [MSU](#driver-msu) `ziraatpay` |

## Havale ve EFT

[Havale sürücüsü](#driver-havale) (`havale`) müşteriye IBAN, tutar ve siparişe özel açıklama kodu verir. [Garanti BBVA hesap hareketlerini](examples/statement/garanti.php) okuyabilir ve gelen ödemeleri [bekleyen siparişlerle eşleştirebilirsiniz](examples/havale.php).

## Neden VPOS?

- **Tek entegrasyonla birden fazla banka.** Ödeme isteğini aynı biçimde oluşturursunuz. VPOS, isteği seçtiğiniz bankanın beklediği biçime dönüştürür ve banka yanıtını ortak bir işlem durumuyla döndürür.
- **Ödeme ekranı seçimi.** Kart bilgilerini kendi ödeme formunuzda alabilir veya müşteriyi bankanın ya da ödeme kuruluşunun ödeme sayfasına yönlendirebilirsiniz.
- **Taksitli satış.** Müşterinin kartına ve sepet tutarına göre sunulan taksit seçeneklerini, aylık ödemeyi ve toplam tutarı gösterebilirsiniz.
- **Ön provizyon ve tahsilat.** Örneğin sipariş alırken kart limitinde tutarı bloke edebilir, ürünü kargoya verdiğinizde tahsil edebilirsiniz.
- **Satış sonrası işlemler.** Ödemeyi iptal edebilir, tutarın tamamını veya yalnızca iade edilen ürünlerin bedelini müşteriye geri ödeyebilirsiniz.

Kullanabileceğiniz işlemler seçtiğiniz sanal POS’a ve üye işyeri anlaşmanıza bağlıdır. VPOS herhangi bir PHP framework’üne bağlı değildir. Çalışmak için ek Composer paketi gerektirmez.

## Kurulum

PHP `^8.3` ve `curl`, `dom`, `json`, `mbstring`, `openssl` eklentileri gerekir.

```bash
composer require squirtle/vpos
```

Kaynak koddan çalışıyorsanız proje kökünde `composer install` komutunu kullanın. Örnekler ve testler bu dizinden çalışır.

## Kullanım

### İlk 3D Secure ödeme

3D Secure ödemede önce işlemi başlatır ve müşteriyi bankanın doğrulama ekranına yönlendirirsiniz. Müşteri geri döndüğünde bankanın gönderdiği yanıtı kontrol ederek ödemeyi tamamlarsınız.

Bu örnek her iki adımı da tek dosyada çalıştırır. `Vpos::fake()` bankaya bağlanmadan deneme yapmanızı sağlar. `Fake::sign()` bankadan gelecek imzalı yanıtı üretir.

```php
<?php

declare(strict_types=1);

use Vpos\Driver\Fake;
use Vpos\Enum\Currency;
use Vpos\Payment\Card;
use Vpos\Payment\Money;
use Vpos\Payment\Pending;
use Vpos\Payment\Request;
use Vpos\Vpos;

require 'vendor/autoload.php';

$vpos = Vpos::fake();
$request = new Request(
    order: 'ORDER-1001',
    amount: Money::of('149.90', Currency::TRY),
    card: new Card('9792000000000001', 12, 2035, '741', 'Demo'),
    redirect: 'https://shop.test/payments/return',
);

$init = $vpos->pay($request);
if (!$init->redirect() || $init->pending === null || $init->action === null) {
    throw new RuntimeException('Ödeme başlatılamadı.');
}

// İlk istekte kaydı sunucuda saklayın ve HTML çıktısını tarayıcıya gönderin.
$stored = $init->pending->array();
$html = $init->action->render();

// Dönüş isteğinde kaydı sunucudan, yanıtı sağlayıcıdan alın.
$pending = Pending::from($stored);
$callback = Fake::sign($pending);
$result = $vpos->complete($pending, $callback);

echo $result->status->value; // paid
```

`Money::of('149.90', Currency::TRY)` ve `Money::minor(14990, Currency::TRY)` aynı tutarı ifade eder. Sipariş tutarını sunucuda hesaplayın. Ondalık değerleri metin olarak verin.

### Bankaya bağlanma

Aşağıdaki örnek, İş Bankası’nın Nestpay test ortamını kullanır. Bankanın verdiği mağaza numarasını, API kullanıcı adını, parolayı ve 3D Secure anahtarını ortam değişkenlerine kaydedin. `isbank` hangi sanal POS’un kullanılacağını, `currencies` ise hangi para birimlerinde ödeme kabul edeceğinizi belirler.

```php
use Vpos\Enum\Capability;
use Vpos\Enum\Currency;
use Vpos\Vpos;

$vpos = Vpos::make('isbank', [
    'client' => ['id' => $_ENV['ISBANK_CLIENT_ID']],
    'username' => $_ENV['ISBANK_USERNAME'],
    'password' => $_ENV['ISBANK_PASSWORD'],
    'store' => ['key' => $_ENV['ISBANK_STORE_KEY'], 'type' => '3d'],
    'currencies' => [Currency::TRY],
], sandbox: true);

$manifest = $vpos->manifest();
$canRefund = $manifest->supports(Capability::REFUND);
```

### Ödeme sonucunu işleme

1. `pay()` bir yönlendirme döndürürse `pending` kaydını siparişle birlikte saklayın. `action->render()` ile oluşturulan HTML’yi müşterinin tarayıcısına gönderin.
2. Müşteri bankadan döndüğünde ilgili siparişin `Pending` kaydını yükleyin. Nestpay için `$vpos->complete($pending, $_POST)` çağrısıyla bankanın yanıtını doğrulayın.
3. PayTR gibi ödeme sonucunu doğrudan sunucunuza bildiren sağlayıcılarda `webhook()` metoduna bildirimin ham içeriğini ve HTTP başlıklarını iletin.

| Durum | Anlamı ve sonraki adım |
| --- | --- |
| `action` | Müşterinin ödeme veya doğrulama ekranında işlemi tamamlaması gerekiyor. |
| `pending` | Ödeme henüz kesinleşmedi. Havale için müşteriye hesap bilgilerini ve açıklama kodunu gösterin. |
| `authorized` | Banka tutarı kartta bloke etti. Tahsilat için `capture()` desteğini kontrol edin. |
| `paid` | Tahsilat başarılı. Siparişi, tutarı ve para birimini kontrol edip ödemeyi bir kez kaydedin. |
| `declined` | Banka veya ödeme kuruluşu işlemi reddetti. Ret nedenini `error` alanından kontrol edin. |
| `failed` | İşlem tamamlanamadı. Hata kodunu inceleyin. |
| `unknown` | İşlemin sonucu belirsiz. Yeniden tahsilat denemeden önce sağlayıcıdan sonucu doğrulayın. |
| `cancelled` | Satış iptal edildi. |
| `refunded`, `partial` | İade işlemi başarılı olduğunda `refunded` dönebilir. Sipariş sorgusunda `partial`, satış tutarının bir kısmının iade edildiğini gösterir. |

## Sağlayıcılar, Kurulum Alanları ve Örnekler

### Ödeme tipleri

| Ödeme modeli | Müşteri kart bilgilerini nerede girer? | Ödeme nasıl tamamlanır? |
| --- | --- | --- |
| NonSecure | Mağazanın ödeme formunda | Kart sahibinden 3D Secure doğrulaması istenmeden ödeme talebi bankaya gönderilir. `secure: false` ile seçilir. |
| 3D Secure | Mağazanın ödeme formunda | Banka kart sahibini doğrular. Ardından mağaza `complete()` ile ödeme işlemini tamamlar. Varsayılan modeldir. |
| 3DPay | Mağazanın ödeme formunda | Banka doğrulama ve ödeme işlemini birlikte yürütür. Mağaza dönüşte işlem sonucunu doğrular. |
| 3DHost | Bankanın ödeme sayfasında | Kart bilgilerinin alınması, doğrulama ve ödeme adımlarını banka yönetir. |

**Sağlayıcının ödeme sayfası** seçeneğinde müşteri kart bilgilerini bankanın veya ödeme kuruluşunun sunduğu forma girer. Bu form ayrı bir sayfada açılabilir veya PayTR iFrame örneğindeki gibi mağazanın sayfasına yerleştirilebilir. Bu seçeneği `hosted: true` ile kullanabilirsiniz.

**Ön provizyon** kart limitinde satış tutarı kadar bloke oluşturur. `capture: false` ile ön provizyon talep edersiniz. **Provizyonu tahsil etme** sütunu, bloke edilen tutarı daha sonra `capture()` ile tahsil edip edemeyeceğinizi gösterir.

Her satır bir sanal POS sürücüsünü, yani VPOS’un ilgili bankayla iletişim kuran bölümünü gösterir. **✓** desteklenen işlemleri, **–** kütüphanede desteği bulunmayan işlemleri belirtir.

| Sürücü | NonSecure | 3D Secure | 3DPay | 3DHost | Sağlayıcının ödeme sayfası | Ön provizyon | Provizyonu tahsil etme |
| --- | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| [Nestpay](#driver-nestpay) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| [Garanti BBVA](#driver-garanti) | ✓ | ✓ | ✓ | – | – | ✓ | ✓ |
| [iyzico](#driver-iyzico) | ✓ | ✓ | – | – | ✓ | ✓ | ✓ |
| [Akbank](#driver-akbank) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| [Yapı Kredi PosNet](#driver-posnet) | ✓ | ✓ | – | – | – | ✓ | ✓ |
| [Albaraka PosNet V1](#driver-posnet_v1) | ✓ | ✓ | – | – | ✓ | ✓ | ✓ |
| [PayFor](#driver-payfor) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| [PayFlex](#driver-payflex) | ✓ | ✓ | – | – | – | ✓ | ✓ |
| [DenizBank InterPOS](#driver-interpos) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| [Kuveyt Türk](#driver-kuveytturk) | – | ✓ | – | – | – | – | – |
| [Vakıf Katılım](#driver-vakif_katilim) | – | ✓ | – | – | – | – | – |
| [CCPayment](#driver-ccpayment) | ✓ | ✓ | – | – | – | – | – |
| [MSU](#driver-msu) | ✓ | ✓ | – | – | – | ✓ | ✓ |
| [PayTR](#driver-paytr) | ✓ | ✓ | – | – | ✓ | – | – |
| [Param](#driver-param) | ✓ | ✓ | – | – | – | ✓ | ✓ |
| [Tosla](#driver-tosla) | ✓ | ✓ | – | – | ✓ | ✓ | ✓ |
| [Moka United](#driver-moka) | ✓ | ✓ | – | – | – | ✓ | – |
| [Ahlpay](#driver-ahlpay) | ✓ | ✓ | – | – | – | – | – |
| [Paynkolay](#driver-paynkolay) | ✓ | ✓ | – | – | – | – | – |
| [Paynet](#driver-paynet) | ✓ | ✓ | – | – | – | – | – |
| [Tami](#driver-tami) | ✓ | ✓ | – | – | – | – | – |
| [Craftgate](#driver-craftgate) | ✓ | ✓ | – | – | ✓ | ✓ | ✓ |
| [Lidio](#driver-lidio) | ✓ | ✓ | – | – | – | ✓ | – |
| [Havale / EFT](#driver-havale) | – | – | – | – | – | – | – |

Havale ve EFT’de `pay()` müşteriye gösterilecek IBAN’ı ve siparişe özel açıklama kodunu içeren bir ödeme talimatı oluşturur. Hesaba gelen tutar siparişle eşleştiğinde `confirm()` ile ödemeyi onaylayabilirsiniz.

### Desteklenen sorgular ve satış sonrası işlemler

- **İptal** için `cancel()`, **tam veya kısmi iade** için `refund()` kullanılır. Örneğin 1.500 TL’lik bir siparişin yalnızca 400 TL’lik ürününü iade etmek için kısmi iade desteği gerekir.
- **BIN sorgusu** kart numarasının ilk hanelerinden kartı veren banka ve kart programı gibi bilgileri getirir.
- **Taksit sorgusu** belirli bir kart ve sepet tutarı için taksit seçeneklerini getirir. Bir sanal POS taksitli satışa izin verse bile taksit tutarlarını sorgulama hizmeti sunmayabilir.
- **Webhook**, ödeme kuruluşunun işlem sonucunu doğrudan mağazanın sunucusuna gönderdiği bildirimdir.

| Sürücü | İptal | İade | Kısmi iade | Durum sorgusu | BIN sorgusu | Taksit sorgusu | Webhook |
| --- | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| [Nestpay](#driver-nestpay) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [Garanti BBVA](#driver-garanti) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [iyzico](#driver-iyzico) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| [Akbank](#driver-akbank) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [Yapı Kredi PosNet](#driver-posnet) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [Albaraka PosNet V1](#driver-posnet_v1) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [PayFor](#driver-payfor) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [PayFlex](#driver-payflex) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [DenizBank InterPOS](#driver-interpos) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [Kuveyt Türk](#driver-kuveytturk) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [Vakıf Katılım](#driver-vakif_katilim) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [CCPayment](#driver-ccpayment) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [MSU](#driver-msu) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [PayTR](#driver-paytr) | – | ✓ | ✓ | ✓ | – | – | ✓ |
| [Param](#driver-param) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [Tosla](#driver-tosla) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [Moka United](#driver-moka) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [Ahlpay](#driver-ahlpay) | ✓ | ✓ | ✓ | ✓ | – | ✓ | – |
| [Paynkolay](#driver-paynkolay) | ✓ | ✓ | ✓ | ✓ | – | ✓ | – |
| [Paynet](#driver-paynet) | ✓ | ✓ | ✓ | ✓ | – | ✓ | – |
| [Tami](#driver-tami) | ✓ | ✓ | ✓ | ✓ | – | ✓ | – |
| [Craftgate](#driver-craftgate) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| [Lidio](#driver-lidio) | ✓ | ✓ | ✓ | ✓ | – | – | – |
| [Havale / EFT](#driver-havale) | – | – | – | – | – | – | – |

### Diğer işlemler

| İşlem | Nasıl kullanılır? |
| --- | --- |
| Ödeme durumu | `query()` ile tek bir işlemin güncel durumunu sorgulayın. Craftgate için sağlayıcının işlem numarasını, Paynet için sipariş numaranızı kullanın. |
| Sipariş geçmişi | Kütüphane siparişin tüm işlem geçmişini getiren bir metot veya özel sorgu desteği sunmaz. Geçmişi göstermek için her durum değişikliğini uygulamanızda kaydedin. |
| Taksit tutarları ve oranlar | `installments($bin, $amount)` taksit sayısını, her taksitin tutarını, toplam ödemeyi ve varsa kart programını verir. Sonuçta ayrı bir faiz veya komisyon oranı alanı bulunmaz. |
| Kart saklama | Craftgate’te `store()` ile kartı sağlayıcıya kaydedin. Kart kaydını silmek için `forget()` kullanın. |
| Kayıtlı kartla ödeme | Craftgate ve Lidio’da sağlayıcının verdiği kart tanımlayıcısıyla `recur()` çağırın. |
| Ödeme bağlantısı | Craftgate’te `link()` ile müşteriye gönderebileceğiniz bir ödeme bağlantısı oluşturun. |
| Hesap hareketleri | `Statement\Garanti` ile belirli tarihler arasındaki hareketleri alın. `Matcher` ile açıklama kodu, IBAN, tutar ve para birimini bekleyen siparişlerle karşılaştırın. |

### Kurulum alanları

Bankanızın veya ödeme kuruluşunuzun adını aşağıdaki listeden seçin. Her bölümde `Vpos::make()` çağrısında kullanacağınız sağlayıcı kodunu, kabul edilen para birimlerini ve gerekli ayarları bulabilirsiniz.

Örneğin tabloda `merchant.id` olarak gösterilen üye işyeri numarasını PHP’de `['merchant' => ['id' => '100001']]` şeklinde yazın. Örnekleri kullanmak için dosyanın başına `use Vpos\Vpos;` ekleyin. `$_ENV` içindeki değişken adlarını kendi uygulamanıza göre düzenleyin.

Aynı bilgileri komut satırından da inceleyebilirsiniz.

```bash
php examples/capabilities.php
php examples/capabilities.php garanti
php examples/provider/setup.php
```

<a id="driver-nestpay"></a>
<details>
<summary><strong>Nestpay</strong> · isbank · halkbank · ziraat-nestpay · teb · sekerbank · ing · anadolubank · alternatifbank · turkiyefinans · cardplus · akbank-nestpay · qnb-nestpay</summary>

İş Bankası (`isbank`), Halkbank (`halkbank`), Ziraat Bankası (Nestpay) (`ziraat-nestpay`), TEB (`teb`), Şekerbank (`sekerbank`), ING Bank (`ing`), Anadolubank (`anadolubank`), Alternatif Bank (`alternatifbank`), Türkiye Finans (`turkiyefinans`), Cardplus (`cardplus`), Akbank (Nestpay) (`akbank-nestpay`), QNB Finansbank (Nestpay) (`qnb-nestpay`)

**Para birimleri** TRY, USD, EUR, GBP, JPY, RUB

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `client.id` | Evet | Hayır | Mağaza / Client ID |
| `username` | Evet | Hayır | API Kullanıcı Adı |
| `password` | Evet | Evet | API Parolası |
| `store.key` | Evet | Evet | 3D Store Key |
| `store.type` | Hayır | Hayır | 3D Modeli (3d, 3d_pay, 3d_host, 3d_pay_hosting) |
| `secure.partial` | Hayır | Hayır | Kısmi 3D Secure doğrulamasını kabul et (`mdStatus` değeri 2, 3 veya 4) |

```php
$vpos = Vpos::make('isbank', [
    'client' => [
        'id' => $_ENV['ISBANK_CLIENT_ID'],
    ],
    'username' => $_ENV['ISBANK_USERNAME'],
    'password' => $_ENV['ISBANK_PASSWORD'],
    'store' => [
        'key' => $_ENV['ISBANK_STORE_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-garanti"></a>
<details>
<summary><strong>Garanti BBVA</strong> · garanti</summary>

Garanti BBVA (`garanti`)

**Para birimleri** TRY, USD, EUR, GBP, JPY

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant.id` | Evet | Hayır | Üye İşyeri No (MerchantID) |
| `terminal.id` | Evet | Hayır | Terminal ID |
| `password` | Evet | Evet | Provizyon Parolası (PROVAUT) |
| `store.key` | Evet | Evet | 3D Güvenlik Anahtarı (Store Key) |
| `username` | Hayır | Hayır | Provizyon Kullanıcı Adı |
| `refund.username` | Hayır | Hayır | İptal/İade Kullanıcı Adı |
| `refund.password` | Hayır | Evet | İptal/İade Parolası |
| `store.type` | Hayır | Hayır | 3D Güvenlik Seviyesi (3D veya 3D_PAY) |
| `secure.partial` | Hayır | Hayır | Kısmi 3D Secure doğrulamasını kabul et (`mdstatus` değeri 2, 3 veya 4) |

```php
$vpos = Vpos::make('garanti', [
    'merchant' => [
        'id' => $_ENV['GARANTI_MERCHANT_ID'],
    ],
    'terminal' => [
        'id' => $_ENV['GARANTI_TERMINAL_ID'],
    ],
    'password' => $_ENV['GARANTI_PASSWORD'],
    'store' => [
        'key' => $_ENV['GARANTI_STORE_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-iyzico"></a>
<details>
<summary><strong>iyzico</strong> · iyzico</summary>

iyzico (`iyzico`)

**Para birimleri** TRY, USD, EUR, GBP, JPY, RUB

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `api.key` | Evet | Hayır | API Anahtarı (apiKey) |
| `secret.key` | Evet | Evet | Gizli Anahtar (secretKey) |
| `secure.partial` | Hayır | Hayır | Kısmi 3D Secure doğrulamasını kabul et (`mdStatus` değeri 2, 3 veya 4) |

```php
$vpos = Vpos::make('iyzico', [
    'api' => [
        'key' => $_ENV['IYZICO_API_KEY'],
    ],
    'secret' => [
        'key' => $_ENV['IYZICO_SECRET_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-akbank"></a>
<details>
<summary><strong>Akbank</strong> · akbank</summary>

Akbank (`akbank`)

**Para birimleri** TRY, USD, EUR, GBP, JPY, RUB

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant.safe.id` | Evet | Hayır | Merchant Safe ID |
| `terminal.safe.id` | Evet | Hayır | Terminal Safe ID |
| `secret.key` | Evet | Evet | Gizli Anahtar (Secret Key) |
| `payment.model` | Hayır | Hayır | 3D Modeli (3D, 3D_PAY, 3D_PAY_HOSTING) |
| `secure.partial` | Hayır | Hayır | Kısmi 3D Secure doğrulamasını kabul et (`mdStatus` değeri 2, 3 veya 4) |

```php
$vpos = Vpos::make('akbank', [
    'merchant' => [
        'safe' => [
            'id' => $_ENV['AKBANK_MERCHANT_SAFE_ID'],
        ],
    ],
    'terminal' => [
        'safe' => [
            'id' => $_ENV['AKBANK_TERMINAL_SAFE_ID'],
        ],
    ],
    'secret' => [
        'key' => $_ENV['AKBANK_SECRET_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-posnet"></a>
<details>
<summary><strong>Yapı Kredi PosNet</strong> · yapikredi</summary>

Yapı Kredi (`yapikredi`)

**Para birimleri** TRY, USD, EUR, GBP, JPY, RUB

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant.id` | Evet | Hayır | Üye İşyeri No (mid) |
| `terminal.id` | Evet | Hayır | Terminal No (tid) |
| `posnet.id` | Evet | Hayır | PosNet ID |
| `encryption.key` | Evet | Evet | Şifreleme Anahtarı (encKey) |
| `secure.partial` | Hayır | Hayır | Kısmi 3D Secure doğrulamasını kabul et (`mdStatus` değeri 2, 3 veya 4) |

```php
$vpos = Vpos::make('yapikredi', [
    'merchant' => [
        'id' => $_ENV['YAPIKREDI_MERCHANT_ID'],
    ],
    'terminal' => [
        'id' => $_ENV['YAPIKREDI_TERMINAL_ID'],
    ],
    'posnet' => [
        'id' => $_ENV['YAPIKREDI_POSNET_ID'],
    ],
    'encryption' => [
        'key' => $_ENV['YAPIKREDI_ENCRYPTION_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-posnet_v1"></a>
<details>
<summary><strong>Albaraka PosNet V1</strong> · albaraka</summary>

Albaraka Türk (`albaraka`)

**Para birimleri** TRY, USD, EUR, GBP, JPY, RUB

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant.id` | Evet | Hayır | Üye İşyeri No (MerchantNo) |
| `terminal.id` | Evet | Hayır | Terminal No (TerminalNo) |
| `posnet.id` | Evet | Hayır | PosnetID |
| `secret.key` | Evet | Evet | Şifreleme Anahtarı (Secret Key) |
| `secure.partial` | Hayır | Hayır | Kısmi 3D Secure doğrulamasını kabul et (`MdStatus` değeri 2, 3 veya 4) |

```php
$vpos = Vpos::make('albaraka', [
    'merchant' => [
        'id' => $_ENV['ALBARAKA_MERCHANT_ID'],
    ],
    'terminal' => [
        'id' => $_ENV['ALBARAKA_TERMINAL_ID'],
    ],
    'posnet' => [
        'id' => $_ENV['ALBARAKA_POSNET_ID'],
    ],
    'secret' => [
        'key' => $_ENV['ALBARAKA_SECRET_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-payfor"></a>
<details>
<summary><strong>PayFor</strong> · qnb · ziraat-katilim</summary>

QNB Finansbank (PayFor) (`qnb`), Ziraat Katılım (PayFor) (`ziraat-katilim`)

**Para birimleri** TRY, USD, EUR, GBP

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant.id` | Evet | Hayır | Üye İşyeri No (MerchantId) |
| `user.code` | Evet | Hayır | Kullanıcı Kodu (UserCode) |
| `user.password` | Evet | Evet | Kullanıcı Parolası (UserPass) |
| `store.key` | Evet | Evet | 3D Mağaza Anahtarı (MerchantPass) |
| `member.id` | Hayır | Hayır | Kurum Kodu (MbrId) |
| `secure.type` | Hayır | Hayır | 3D Modeli (3DModel, 3DPay, 3DHost) |
| `secure.partial` | Hayır | Hayır | Kısmi 3D Secure doğrulamasını kabul et (`3DStatus` değeri 2, 3 veya 4) |

```php
$vpos = Vpos::make('qnb', [
    'merchant' => [
        'id' => $_ENV['QNB_MERCHANT_ID'],
    ],
    'user' => [
        'code' => $_ENV['QNB_USER_CODE'],
        'password' => $_ENV['QNB_USER_PASSWORD'],
    ],
    'store' => [
        'key' => $_ENV['QNB_STORE_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-payflex"></a>
<details>
<summary><strong>PayFlex</strong> · vakifbank · ziraat-payflex</summary>

VakıfBank (Standart API) (`vakifbank`), Ziraat Bankası (PayFlex V4) (`ziraat-payflex`)

**Para birimleri** TRY, USD, EUR, GBP

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant.id` | Evet | Hayır | Üye İşyeri No (MerchantId) |
| `password` | Evet | Evet | Üye İşyeri Parolası (Password) |
| `terminal.number` | Evet | Hayır | Terminal No (TerminalNo) |

```php
$vpos = Vpos::make('vakifbank', [
    'merchant' => [
        'id' => $_ENV['VAKIFBANK_MERCHANT_ID'],
    ],
    'password' => $_ENV['VAKIFBANK_PASSWORD'],
    'terminal' => [
        'number' => $_ENV['VAKIFBANK_TERMINAL_NUMBER'],
    ],
], sandbox: true);
```

</details>

<a id="driver-interpos"></a>
<details>
<summary><strong>DenizBank InterPOS</strong> · denizbank</summary>

DenizBank (InterPOS) (`denizbank`)

**Para birimleri** TRY, USD, EUR, GBP

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `shop.code` | Evet | Hayır | Mağaza Kodu (ShopCode) |
| `user.code` | Evet | Hayır | Kullanıcı Kodu (UserCode) |
| `user.password` | Evet | Evet | Kullanıcı Parolası (UserPass) |
| `store.key` | Evet | Evet | 3D Anahtarı (MerchantPass) |
| `secure.type` | Hayır | Hayır | 3D Modeli (3DModel, 3DPay, 3DHost) |
| `secure.partial` | Hayır | Hayır | Kısmi 3D Secure doğrulamasını kabul et (`3DStatus` değeri 2, 3 veya 4) |

```php
$vpos = Vpos::make('denizbank', [
    'shop' => [
        'code' => $_ENV['DENIZBANK_SHOP_CODE'],
    ],
    'user' => [
        'code' => $_ENV['DENIZBANK_USER_CODE'],
        'password' => $_ENV['DENIZBANK_USER_PASSWORD'],
    ],
    'store' => [
        'key' => $_ENV['DENIZBANK_STORE_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-kuveytturk"></a>
<details>
<summary><strong>Kuveyt Türk</strong> · kuveytturk</summary>

Kuveyt Türk (`kuveytturk`)

**Para birimleri** TRY, USD, EUR

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant.id` | Evet | Hayır | Mağaza Kodu (MerchantId) |
| `customer.id` | Evet | Hayır | Müşteri No (CustomerId) |
| `username` | Evet | Hayır | API Kullanıcı Adı (UserName) |
| `password` | Evet | Evet | API Parolası (Password) |

```php
$vpos = Vpos::make('kuveytturk', [
    'merchant' => [
        'id' => $_ENV['KUVEYTTURK_MERCHANT_ID'],
    ],
    'customer' => [
        'id' => $_ENV['KUVEYTTURK_CUSTOMER_ID'],
    ],
    'username' => $_ENV['KUVEYTTURK_USERNAME'],
    'password' => $_ENV['KUVEYTTURK_PASSWORD'],
], sandbox: true);
```

</details>

<a id="driver-vakif_katilim"></a>
<details>
<summary><strong>Vakıf Katılım</strong> · vakif-katilim</summary>

Vakıf Katılım (`vakif-katilim`)

**Para birimleri** TRY, USD, EUR, GBP, JPY, RUB

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant.id` | Evet | Hayır | Mağaza Kodu (MerchantId) |
| `customer.id` | Evet | Hayır | Müşteri No (CustomerId) |
| `username` | Evet | Hayır | API Kullanıcı Adı (UserName) |
| `password` | Evet | Evet | API Parolası (Password) |

```php
$vpos = Vpos::make('vakif-katilim', [
    'merchant' => [
        'id' => $_ENV['VAKIF_KATILIM_MERCHANT_ID'],
    ],
    'customer' => [
        'id' => $_ENV['VAKIF_KATILIM_CUSTOMER_ID'],
    ],
    'username' => $_ENV['VAKIF_KATILIM_USERNAME'],
    'password' => $_ENV['VAKIF_KATILIM_PASSWORD'],
], sandbox: true);
```

</details>

<a id="driver-ccpayment"></a>
<details>
<summary><strong>CCPayment</strong> · sipay · qnbpay · halkode · vepara · paybull · parolapara · iqmoney</summary>

Sipay (`sipay`), QNBpay (`qnbpay`), HalkÖde (`halkode`), Vepara (`vepara`), PayBull (`paybull`), Parolapara (`parolapara`), IQmoney (`iqmoney`)

**Para birimleri** TRY, USD, EUR, GBP

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `app.id` | Evet | Hayır | Uygulama Anahtarı (app_id) |
| `app.secret` | Evet | Evet | Uygulama Gizli Anahtarı (app_secret) |
| `merchant.key` | Evet | Evet | Üye İşyeri Anahtarı (merchant_key) |
| `secure.partial` | Hayır | Hayır | Kısmi 3D Secure doğrulamasını kabul et (`md_status` değeri 2, 3 veya 4) |

```php
$vpos = Vpos::make('sipay', [
    'app' => [
        'id' => $_ENV['SIPAY_APP_ID'],
        'secret' => $_ENV['SIPAY_APP_SECRET'],
    ],
    'merchant' => [
        'key' => $_ENV['SIPAY_MERCHANT_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-msu"></a>
<details>
<summary><strong>MSU</strong> · payten · paratika · ziraatpay · vakifpays</summary>

Payten (MSU) (`payten`), Paratika (`paratika`), ZiraatPay (`ziraatpay`), VakıfPayS (`vakifpays`)

**Para birimleri** TRY, USD, EUR, GBP

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant` | Evet | Hayır | Üye İşyeri Kodu (MERCHANT) |
| `api.username` | Evet | Hayır | API Kullanıcı Adı (MERCHANTUSER) |
| `api.password` | Evet | Evet | API Parolası (MERCHANTPASSWORD) |

```php
$vpos = Vpos::make('payten', [
    'merchant' => $_ENV['PAYTEN_MERCHANT'],
    'api' => [
        'username' => $_ENV['PAYTEN_API_USERNAME'],
        'password' => $_ENV['PAYTEN_API_PASSWORD'],
    ],
], sandbox: true);
```

</details>

<a id="driver-paytr"></a>
<details>
<summary><strong>PayTR</strong> · paytr</summary>

PayTR (`paytr`)

**Para birimleri** TRY, USD, EUR, GBP, RUB

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant.id` | Evet | Hayır | Mağaza No (merchant_id) |
| `merchant.key` | Evet | Evet | Mağaza Parolası (merchant_key) |
| `merchant.salt` | Evet | Evet | Mağaza Gizli Anahtarı (merchant_salt) |

```php
$vpos = Vpos::make('paytr', [
    'merchant' => [
        'id' => $_ENV['PAYTR_MERCHANT_ID'],
        'key' => $_ENV['PAYTR_MERCHANT_KEY'],
        'salt' => $_ENV['PAYTR_MERCHANT_SALT'],
    ],
], sandbox: true);
```

</details>

<a id="driver-param"></a>
<details>
<summary><strong>Param</strong> · param</summary>

Param (`param`)

**Para birimleri** TRY, USD, EUR, GBP

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `client.code` | Evet | Hayır | CLIENT_CODE (Üye İşyeri Kodu) |
| `client.username` | Evet | Hayır | CLIENT_USERNAME |
| `client.password` | Evet | Evet | CLIENT_PASSWORD |
| `guid` | Evet | Evet | GUID (Üye İşyeri Anahtarı) |

```php
$vpos = Vpos::make('param', [
    'client' => [
        'code' => $_ENV['PARAM_CLIENT_CODE'],
        'username' => $_ENV['PARAM_CLIENT_USERNAME'],
        'password' => $_ENV['PARAM_CLIENT_PASSWORD'],
    ],
    'guid' => $_ENV['PARAM_GUID'],
], sandbox: true);
```

</details>

<a id="driver-tosla"></a>
<details>
<summary><strong>Tosla</strong> · tosla</summary>

Tosla (AKÖde) (`tosla`)

**Para birimleri** TRY, USD, EUR

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `client.id` | Evet | Hayır | ClientId (Üye İşyeri No) |
| `api.user` | Evet | Hayır | ApiUser (API Kullanıcı Adı) |
| `api.password` | Evet | Evet | ApiPass (API Parolası) |

```php
$vpos = Vpos::make('tosla', [
    'client' => [
        'id' => $_ENV['TOSLA_CLIENT_ID'],
    ],
    'api' => [
        'user' => $_ENV['TOSLA_API_USER'],
        'password' => $_ENV['TOSLA_API_PASSWORD'],
    ],
], sandbox: true);
```

</details>

<a id="driver-moka"></a>
<details>
<summary><strong>Moka United</strong> · moka</summary>

Moka United (`moka`)

**Para birimleri** TRY, USD, EUR, GBP

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `dealer.code` | Evet | Hayır | DealerCode (Bayi Kodu) |
| `username` | Evet | Hayır | Username (API Kullanıcı Adı) |
| `password` | Evet | Evet | Password (API Parolası) |

```php
$vpos = Vpos::make('moka', [
    'dealer' => [
        'code' => $_ENV['MOKA_DEALER_CODE'],
    ],
    'username' => $_ENV['MOKA_USERNAME'],
    'password' => $_ENV['MOKA_PASSWORD'],
], sandbox: true);
```

</details>

<a id="driver-ahlpay"></a>
<details>
<summary><strong>Ahlpay</strong> · ahlpay</summary>

Ahlpay (`ahlpay`)

**Para birimleri** TRY, USD, EUR

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `member.id` | Evet | Hayır | MemberId (Üye Kodu) |
| `email` | Evet | Hayır | E-posta / UserCode |
| `password` | Evet | Evet | API Parolası |
| `store.key` | Evet | Evet | Hash Parolası (StoreKey) |

```php
$vpos = Vpos::make('ahlpay', [
    'member' => [
        'id' => $_ENV['AHLPAY_MEMBER_ID'],
    ],
    'email' => $_ENV['AHLPAY_EMAIL'],
    'password' => $_ENV['AHLPAY_PASSWORD'],
    'store' => [
        'key' => $_ENV['AHLPAY_STORE_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-paynkolay"></a>
<details>
<summary><strong>Paynkolay</strong> · paynkolay</summary>

Paynkolay (`paynkolay`)

**Para birimleri** TRY, USD, EUR

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `sx` | Evet | Hayır | SX (Üye İşyeri Anahtarı) |
| `secret.key` | Evet | Evet | Gizli Anahtar (SecretKey) |
| `cancel.key` | Hayır | Evet | İptal/İade SX Anahtarı (farklıysa) |
| `list.key` | Hayır | Evet | Listeleme/Sorgulama SX Anahtarı (farklıysa) |

```php
$vpos = Vpos::make('paynkolay', [
    'sx' => $_ENV['PAYNKOLAY_SX'],
    'secret' => [
        'key' => $_ENV['PAYNKOLAY_SECRET_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-paynet"></a>
<details>
<summary><strong>Paynet</strong> · paynet</summary>

Paynet (`paynet`)

**Para birimleri** TRY, USD, EUR

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `secret.key` | Evet | Evet | Gizli API Anahtarı (Secret Key) |

```php
$vpos = Vpos::make('paynet', [
    'secret' => [
        'key' => $_ENV['PAYNET_SECRET_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-tami"></a>
<details>
<summary><strong>Tami</strong> · tami</summary>

Tami (`tami`)

**Para birimleri** TRY, USD, EUR

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant.number` | Evet | Hayır | Üye İşyeri No (merchantNumber) |
| `terminal.number` | Evet | Hayır | Terminal No (terminalNumber) |
| `secret.key` | Evet | Evet | API Gizli Anahtarı (secretKey) |
| `signing.id` | Evet | Hayır | JWK Anahtar Kimliği (fixedKidValue) |
| `signing.key` | Evet | Evet | JWK Gizli Anahtarı (fixedKValue) |

```php
$vpos = Vpos::make('tami', [
    'merchant' => [
        'number' => $_ENV['TAMI_MERCHANT_NUMBER'],
    ],
    'terminal' => [
        'number' => $_ENV['TAMI_TERMINAL_NUMBER'],
    ],
    'secret' => [
        'key' => $_ENV['TAMI_SECRET_KEY'],
    ],
    'signing' => [
        'id' => $_ENV['TAMI_SIGNING_ID'],
        'key' => $_ENV['TAMI_SIGNING_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-craftgate"></a>
<details>
<summary><strong>Craftgate</strong> · craftgate</summary>

Craftgate (`craftgate`)

**Para birimleri** TRY, USD, EUR, GBP

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `api.key` | Evet | Hayır | API Key (x-api-key) |
| `secret.key` | Evet | Evet | Secret Key |
| `webhook.key` | Hayır | Evet | Webhook Gizli Anahtarı (merchantHookKey) |

```php
$vpos = Vpos::make('craftgate', [
    'api' => [
        'key' => $_ENV['CRAFTGATE_API_KEY'],
    ],
    'secret' => [
        'key' => $_ENV['CRAFTGATE_SECRET_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-lidio"></a>
<details>
<summary><strong>Lidio</strong> · lidio</summary>

Lidio (`lidio`)

**Para birimleri** TRY, USD, EUR, GBP, CHF, RUB, AED, JPY, KWD

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `merchant.code` | Evet | Hayır | MerchantCode (Üye İşyeri Kodu) |
| `api.key` | Evet | Evet | API Key (MxS2S yetkilendirme anahtarı) |
| `merchant.key` | Evet | Evet | MerchantKey (3D ReturnURL hash anahtarı) |

```php
$vpos = Vpos::make('lidio', [
    'merchant' => [
        'code' => $_ENV['LIDIO_MERCHANT_CODE'],
        'key' => $_ENV['LIDIO_MERCHANT_KEY'],
    ],
    'api' => [
        'key' => $_ENV['LIDIO_API_KEY'],
    ],
], sandbox: true);
```

</details>

<a id="driver-havale"></a>
<details>
<summary><strong>Havale / EFT</strong> · havale</summary>

Havale / EFT (`havale`)

**Para birimleri** [Currency](src/Enum/Currency.php) içindeki para birimlerinden aktif hesaplarınızla eşleşenler.

| Alan | Zorunlu | Gizli | Açıklama |
| --- | --- | --- | --- |
| `accounts` | Evet | Hayır | Banka hesapları (id, bank, holder, iban, currency, active) |
| `instructions` | Evet | Hayır | Ödeme talimatı ({reference} içermeli) |
| `ttl` | Hayır | Hayır | Son ödeme süresi (ISO 8601, örn. P3D) |
| `prefix` | Hayır | Hayır | Açıklama kodu ön eki (varsayılan: VPOS) |

```php
$vpos = Vpos::make('havale', [
    'accounts' => [new \Vpos\Payment\Account('demo', 'Banka', 'Demo', 'TR330006100519786457841326', \Vpos\Enum\Currency::TRY)],
    'instructions' => '{amount} {currency} • {iban} • {reference}',
], sandbox: true);
```

</details>

## Mimari

`Vpos::make('isbank', ...)` çağrıldığında [Provider](src/Driver/Provider.php) İş Bankası için Nestpay sürücüsünü seçer. [Manifest](src/Config/Manifest.php) zorunlu ayarları kontrol eder. Nestpay sürücüsü bankanın beklediği isteği hazırlar ve bankadan gelen yanıtı uygulamanın kullanacağı `Result` nesnesine dönüştürür.

Bir işlemi ödeme ekranında sunmadan önce `$vpos->manifest()->supports(Capability::REFUND)` örneğindeki gibi sürücünün o işlemi destekleyip desteklemediğini kontrol edebilirsiniz.

| Dizin | Sorumluluk |
| --- | --- |
| [src/Vpos.php](src/Vpos.php) | Uygulamanın kullandığı ödeme, sorgu, kart ve bildirim API’si |
| [Driver](src/Driver/) | Sağlayıcı kaydı, protokol sürücüleri, imza işlemleri ve hata eşlemeleri |
| [Config](src/Config/) | Alan tanımları, kimlik bilgileri, para birimleri ve ortam adresleri |
| [Contract](src/Contract/) | Sürücü, kart, ödeme işlemleri, HTTP ve hesap hareketi arayüzleri |
| [Payment](src/Payment/) | `Money`, `Card`, `Request`, `Result`, `Pending` ve yönlendirme nesneleri |
| [Enum](src/Enum/) | İşlem yetenekleri, durumlar, hata kodları, kart ağı ve para birimi |
| [Failure](src/Failure/) | Ayar, bağlantı ve desteklenmeyen işlem hataları |
| [Http](src/Http/) | cURL istemcisi, HTTP istek ve yanıt tipleri |
| [Statement](src/Statement/) | Garanti hesap hareketleri, eşleştirme ve inceleme raporları |
| [Support](src/Support/) | Maskeleme, imza, IBAN ve XML yardımcıları |

Yeni bir banka mevcut protokolü kullanıyorsa `Vpos::extend()` ile sürücüyü ve `test`, `live` adreslerini kaydedin. 3D adresinin anahtarı `3d` olarak tanımlanır. Yeni protokoller için [örnek sürücüyü](examples/support/Checkout.php) inceleyin. `Vpos::reset()` süreçteki tüm özel tanımları temizler.

## Canlıya geçiş

> Örnekler ve otomatik testler yerel yanıtlarla çalışır. Bankaların test veya canlı ortamlarında doğrulama yapılmadı. Canlı ödemeleri açmadan önce kendi üye işyeri hesabınızla ödeme, iptal ve iade işlemlerini deneyin.

1. **Hesap ayarlarını kontrol edin.** Bankanızdan sanal POS’unuzda hangi işlemlerin ve para birimlerinin açık olduğunu öğrenin. Ödeme dönüş ve bildirim adreslerini tanımlayın.
2. **Test ortamını doğrulayın.** `sandbox: true` seçildiğinde de bankaya istek gider. Ziraat PayFlex sorgu adresi, Vakıf Katılım API adresi ve PayTR adresleri test ve canlı ortamda aynıdır. PayTR sürücüsü ödeme başlatırken ayrıca `test_mode` gönderir.
3. **Başarısız işlemleri de deneyin.** Bankanın ödemeyi reddettiği, imzanın geçersiz olduğu veya bağlantının kesildiği durumları kontrol edin. Ziraat Katılım PayFor kullanıyorsanız dönüş imzasını, PayFlex kullanıyorsanız 3D doğrulamasından sonraki provizyon adımını bankanızla teyit edin.
4. **Mükerrer ödemeleri önleyin.** Aynı bildirim iki kez gelirse siparişi yalnızca bir kez güncelleyin. Bildirim kaydını ve sipariş güncellemesini tek veritabanı işleminde tamamlayın. Bankaya yapılan çağrıları bu işlemin dışında tutun.
5. **İşlem numarasını saklayın.** Zaman aşımında tekrar ödeme almadan önce bankadan ilk işlemin sonucunu sorgulayın. Kart numarasını, CVV’yi, API anahtarlarını veya banka yanıtının tamamını günlüklere yazmayın.

### Ödeme verilerini koruma

- HTTP istekleri ve tarayıcıya gönderilen GET/POST ödeme adresleri için HTTPS kullanın. Sunucunuzun cURL sertifika deposunu güncel tutun.
- `Card`, `Action`, `Http\Request` ve `Http\Response` nesneleri JSON ve hata ayıklama çıktılarında yalnızca sınırlı bilgi gösterir. Ödeme formunu üretmek için `Action::render()` kullanın. Bu çıktıyı günlüklere kaydetmeyin.
- `Pending` kaydını sunucuda saklayın. `complete()` ve `confirm()` çağrılarında ilk işlemin sağlayıcı kodu ve izin verilen para birimi kontrol edilir. Aynı sağlayıcıda birden fazla üye işyeri hesabınız varsa doğru hesabı sipariş kaydınızdan seçin.
- Paket içindeki tekrar kontrolleri ayrı HTTP istekleri arasında kalıcı kayıt tutmaz. Mükerrer işlem kontrolünü uygulamanızın veritabanında da yapın.

## Örnekler

[Örnekleri](examples/) çalıştırmak için proje dizininde aşağıdaki komutlardan birini kullanın. Banka hesabı gerekmez. [Test için hazırlanan HTTP istemcisi](examples/support/Transport.php) bankaya istek göndermeden örnek yanıtlar döndürür.

### Sağlayıcı ve sürücü seçimi

| Komut | Ne gösterir? |
| --- | --- |
| [php examples/capabilities.php](examples/capabilities.php) | Sağlayıcıları ve destekledikleri işlemleri listeler. Komutun sonuna `garanti` eklediğinizde Garanti BBVA’nın kurulum alanlarını ve para birimlerini gösterir. |
| [php examples/provider/setup.php](examples/provider/setup.php) | Her sağlayıcı için zorunlu alanları bulur, örnek ayarlar oluşturur ve ilgili sürücüyü başlatır. |
| [php examples/provider/extend.php](examples/provider/extend.php) | Nestpay kullanan yeni bir banka tanımlar ve ödemeleri Türk lirasıyla sınırlar. |
| [php examples/provider/custom.php](examples/provider/custom.php) | [Örnek bir sürücüyle](examples/support/Checkout.php) XML isteği oluşturur ve müşteriyi ödeme sayfasına yönlendirecek bağlantıyı hazırlar. |

### Kart ve taksit

| Komut | Ne gösterir? |
| --- | --- |
| [php examples/card/inspect.php](examples/card/inspect.php) | Kart numarasını maskeler, Luhn kontrolünü yapar ve farklı para birimlerinde tutarların nasıl gösterildiğini açıklar. |
| [php examples/card/installments.php](examples/card/installments.php) | Kartı veren bankayı sorgular, karta uygun taksit planını seçer ve 3D Secure ödemeyi tamamlar. |
| [php examples/card/stored.php](examples/card/stored.php) | Kartı Craftgate’e kaydeder, kayıtlı kartla ödeme alır ve kart kaydını siler. |

### Ödeme ve bildirim

| Komut | Ne gösterir? |
| --- | --- |
| [php examples/threeds.php](examples/threeds.php) | 3D Secure ödemeyi başlatır, bekleyen işlemi saklar ve banka dönüşünde doğrular. Geçersiz imzayı ve yinelenen yanıtı reddeder. |
| [php examples/payment/models.php](examples/payment/models.php) | İş Bankası Nestpay üzerinden `3d`, `3d_pay` ve `3d_pay_hosting` modellerinin farkını gösterir. |
| [php examples/payment/hosted.php](examples/payment/hosted.php) | Müşteriyi Craftgate ödeme sayfasına yönlendirir ve dönüşte ödeme sonucunu doğrular. |
| [php examples/payment/link.php](examples/payment/link.php) | Craftgate ödeme bağlantısı oluşturur. Ayrı bir örnekte ödeme bildiriminin imzasını doğrular. |
| [php examples/webhook.php](examples/webhook.php) | PayTR iFrame oturumu açar. Bildirimin imzasını, sipariş numarasını ve tutarını kontrol eder. Aynı bildirimi ikinci kez işlemez. |

### Satış sonrası işlemler ve hatalar

| Komut | Ne gösterir? |
| --- | --- |
| [php examples/sync.php](examples/sync.php) | Üç ayrı siparişte ön provizyonu tahsil edip sonucu sorgular, satışı iptal eder ve tam iade yapar. |
| [php examples/payment/refund.php](examples/payment/refund.php) | Paynet üzerinden 150 TL’lik satışın 50 TL’sini iade eder. İade işleminin sonucuyla siparişin kısmi iade durumunu karşılaştırır. |
| [php examples/payment/errors.php](examples/payment/errors.php) | Zaman aşımı, yetersiz bakiye ve desteklenmeyen işlem durumlarında uygulamanın alacağı yanıtları gösterir. |

### Havale ve hesap hareketleri

| Komut | Ne gösterir? |
| --- | --- |
| [php examples/havale.php](examples/havale.php) | Havale talimatı oluşturur. Tutarı eşleşen ödemeyi onaylar, tutarı farklı olanı incelemeye ayırır. |
| [php examples/statement/garanti.php](examples/statement/garanti.php) | Garanti BBVA hesap hareketlerini okur ve seçilen tarih aralığında hesaba giren ve hesaptan çıkan tutarları gösterir. |

## Testler

```bash
composer install
composer validate --strict
composer test
composer security
composer audit --locked
composer analyse
```

`composer security`, PHPUnit testleri arasından güvenlik kontrollerini çalıştırır. Bu grupta kart verilerinin maskelenmesi, HTTPS adresleri, ödeme dönüşlerinin imzası, sağlayıcı ve para birimi eşleşmesi, tekrarlanan bildirimler ve zaman aşımı senaryoları yer alır. `composer audit --locked`, kurulu bağımlılıkların sürümlerini yayımlanmış güvenlik duyurularıyla karşılaştırır.

[PHPUnit testleri](tests/) ödeme modellerini, sürücülerin ortak davranışlarını, imza kontrollerini, HTTP hatalarını ve havale eşleştirmesini kapsar. [PHPStan](phpstan.neon) `src/`, `examples/` ve `tests/` dizinlerini en yüksek seviyede inceler.

```bash
vendor/bin/phpunit tests/Driver
vendor/bin/phpunit tests/Statement
php examples/provider/setup.php
```

[GitHub Actions](.github/workflows/tests.yml) her push ve pull request için PHP 8.3, 8.4 ve 8.5 üzerinde Composer doğrulaması, testler, statik analiz ve çevrimdışı örnekleri çalıştıracak şekilde yapılandırılmıştır.

## Katkıda bulunma

Hata bildirmek veya yeni bir entegrasyon önermek için [GitHub Issues](https://github.com/gulmzugur/vpos/issues) sayfasını kullanabilirsiniz. Hata bildiriminde PHP sürümünü, kullandığınız sanal POS’u, sorunu nasıl tekrarlayabileceğimizi ve beklediğiniz sonucu belirtin.

Kod katkısı için projeyi GitHub’da kendi hesabınıza kopyalayın (fork) ve değişikliğiniz için ayrı bir dal açın. İlgili testleri ve örnekleri güncelleyin. `composer test` ve `composer analyse` komutlarını çalıştırdıktan sonra [pull request](https://github.com/gulmzugur/vpos/pulls) açın.

Yeni bir banka entegrasyonu ekliyorsanız desteklenen işlemleri `Manifest` içinde tanımlayın. [Ortak sürücü testlerini](tests/Contract/DriverCase.php) kullanarak başarılı ve başarısız işlemleri doğrulayın. Hangi işlemleri banka test ortamında denediğinizi belirtin.

Örnek kod ve hata kayıtlarında test verisi kullanın. Kart bilgilerini, müşteri bilgilerini ve üye işyeri parolalarını paylaşmadan önce kaldırın.

## Lisans

VPOS, [MIT lisansı](LICENSE) ile dağıtılır.

© 2026 [gulmzugur](https://github.com/gulmzugur) ve VPOS’a katkıda bulunanlar.
