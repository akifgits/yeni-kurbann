# Aşama 2 — Ortak Katman ve API Kabuğu

Tarih: 2026-12-01 · PHP 8.3.36 · Bağımlılık yok (Composer kullanılmadı)

## Ne yapıldı

| Dosya | İş |
|---|---|
| `app/src/Config.php` | Ayar yükleme: `config.php` + `config.local.php` + ortam değişkenleri (env öncelikli) |
| `app/src/Db.php` | PDO bağlantısı, prepared statement, işlem (`tx`), UUID üretimi, `conn()` hata yönetimi |
| `app/src/Tr.php` | Türkçe `lower`/`upper`/`title`/`key`, **kendi Türkçe alfabe sıralaması** |
| `app/src/Fmt.php` (Tr.php içinde `Fmt`) | Para, tarih, saat, telefon, TC maskeleme |
| `app/src/Tc.php` | TC doğrulama algoritması, AES-256-GCM şifreleme, `hmac` hash, tekrar kontrolü |
| `app/src/V.php` | Doğrulayıcı: zorunlu, metin, sayı, uuid, tarih, e-posta, telefon, özel |
| `app/src/Auth.php` | Oturum (DB tabanlı), giriş/kilit, rol, **`scope()` bölge filtresi** |
| `app/src/Audit.php` | Denetim izi; hassas alanlar maskelenerek yazılır |
| `app/src/Api.php` | Yönlendirici, JSON yanıt, Türkçe hata, `RateLimit` |
| `app/api/index.php` | Tek giriş noktası + ilk rotalar (sağlık, giriş, çıkış, ben, dönem, bölge, özet) |
| `deploy/.htaccess` | `/api/*` → `index.php`, `/app/config` ve `/app/src` erişim yasağı, güvenlik başlıkları |

## Doğrulama (gerçekten çalıştırıldı)

### 1. Sözdizimi
```
12/12 dosya → php -l → OK
```

### 2. Birim testleri — `tests/run.php`
```
GEÇTİ: 42   KALDI: 0
```
Kapsam: Türkçe harf dönüşümü (6 test), Türkçe alfabe sıralaması, para/tarih/telefon biçimi (12),
TC doğrulama + şifreleme (7), doğrulayıcı ve Türkçe hata mesajları (9), UUID üretimi (3).

### 3. HTTP testleri — `php -S 127.0.0.1:8899`

| İstek | Beklenen | Sonuç |
|---|---|---|
| `GET /api/yokboyle` | 404 | ✅ `{"error":"İstenen adres bulunamadı."}` |
| `GET /api/donemler` (jetonsuz) | 401 | ✅ `{"error":"Oturum bulunamadı, lütfen giriş yapın."}` |
| `POST /api/giris` boş gövde | 422 + alan hataları | ✅ `fields: {email, password}` |
| `POST /api/giris` `abc` | 422 | ✅ "geçerli bir e-posta adresi olmalıdır" |
| `POST /api/giris` `a@b` | 422 | ✅ nokta şartı çalışıyor |
| `POST /api/giris` geçerli biçim, DB yok | 503 | ✅ "Veritabanına şu an ulaşılamıyor" |
| `GET /api/saglik` | 200 | ✅ `{"ok":true,"db":"hata","tc":"anahtar-yok"}` |

**Hiçbir testte HTTP 500 sızmadı.**

## Test sırasında bulunan ve düzeltilen 2 gerçek hata

### 1. `Tr::lower()` harfleri küçültmüyordu
`str_replace` eşlemesi yalnız Türkçe özel harfleri değiştiriyor, diğer büyük harfleri (S, K, N) olduğu
gibi bırakıyordu: `"ISPANAK"` → `"ıSPANAK"`. Test bunu yakaladı.

**Düzeltme:** önce `İ→i, I→ı` özel eşlemesi, sonra `mb_strtolower`.

### 2. `strcoll` Türkçe sıralama yapmıyordu
Windows'ta `tr_TR` locale kurulu olmadığı için `strcoll` C locale'e düşüyor, `"Çarşı"` `"Zeytin"`den
sonra sıralanıyordu. **Bu hata canlıda da olurdu** (ProFreeHost Linux'ta da locale garantisi yok).

**Düzeltme:** `Tr::sortKey()` — harfleri 29 harfli Türk alfabesindeki konumuna çevirip sabit genişlikli
sayı üretiyor; `strcmp` ile karşılaştırılıyor. Locale bağımsız, her sunucuda aynı sonuç.

### 3. (Ek) Geçersiz e-posta → HTTP 500
`POST /api/giris` `"abc"` gönderince DB'ye gidip PDO hatası fırlatıyordu. `V::eposta()` kuralı eklendi;
artık DB'ye gitmeden 422 dönüyor.

## Keşfedilen ortam sınırları

- Yerel PHP'de `mbstring` ve `openssl` varsayılan kapalı → `tests/php-test.ini` ile açıldı.
  **ProFreeHost'ta bu eklentilerin açık olduğu doğrulanmalı** (phpMyAdmin → PHP bilgisi veya `phpinfo`).
- `mbstring` yoksa uygulama çalışmaz (`mb_strtolower`, `mb_strlen` her yerde kullanılıyor).
- `openssl` yoksa TC şifreleme devre dışı kalır; sistem çalışır ama TC girilemez.

## Bilinçli tasarım kararları

1. **`Auth::scope()`** — MySQL'de RLS olmadığı için bölge filtresi tek yerden geliyor:
   `[' AND c.region_id = ?', [$bolge]]`. Sorgu başına elle yazmak yasak (yorumla belgelendi).
2. **Hata ayrıntısı sızmaz** — `AppError` dışındaki her şey `logs/hata.log`'a gider, kullanıcıya genel mesaj.
3. **Prepared statement zorunlu** — `PDO::ATTR_EMULATE_PREPARES => false`.
4. **Oturum DB'de** — `sessions` tablosu; PHP `$_SESSION` yerine Bearer token. Çok cihaz + iptal kolay.
5. **Giriş kilidi** — 5 hatalı denemede 15 dakika kilit + IP başına hız sınırı.
6. **Şifre değişiminde tüm oturumlar kapanır.**

## Sırada (Aşama 3)

Çekirdek modüller: Dönem → Bölge → Müşteri → Hayvan → Hisse → Ödeme.
Her modül için: API rotaları + `Auth::scope()` uygulaması + testler.

## Açık konular

1. `mbstring` / `openssl` ProFreeHost'ta açık mı? (doğrulanmalı)
2. MySQL sürümü 8.0.16+ mı? (`CHECK` kısıtları için)
3. `logs/` klasörü yazılabilir mi? (yoksa hata loglama sessiz başarısız olur)
