# ÇATI Kurban — yeni-kurban (sıfırdan yeniden yazım)

Kurban organizasyonu yönetim sistemi. `kurban-alpha` sürümünün ekran düzeni korunarak **temiz** yeniden yazımı.

| | |
|---|---|
| **Durum** | Aşama 1 — veri modeli (onay bekliyor) |
| **Klasör** | `C:\Users\user\isler\yeni-kurban` |
| **Başlangıç** | 2026-12-01 |
| **Hedef hosting** | **ProFreeHost** (PHP 8 + MySQL, `/htdocs`) |
| **Kaynak referans** | `kurban\cati-kurban-web` (salt okuma) |
| **Ekran referansı** | `kurban-alpha-ekranlar\` (24 görüntü) |

## Alınan kararlar

| Konu | Karar |
|---|---|
| Kapsam | 11 modül, mevcut ekran düzeni korunur |
| Hosting | ProFreeHost → **PHP + MySQL** (Postgres yok) |
| TC kimlik no | **Tutulur** — `tc_enc` + `tc_hash` + `tc_son2`; anahtar `config.local.php`'de |
| TC süresi | Sabit süre yok; `is_archived` + 5 yıl **öneri** listesi; **anonimleştirme admin onaylı** |
| Tanıtım/duyuru | Ayrı rıza modeli: `ticari_ileti_izni` + `iys_durum` + `message_log` (kanıt) |
| QR etiketi | **Dağıtım ekibi** — girişli, anonim erişim yok |
| Teslimat durumu | Tek kaynak `shares.stage` |
| Dönem yapısı | Kalıcı (bölge/müşteri/kullanıcı) + dönemlik (hayvan/hisse/ödeme/…) |

## Yol haritası

| Aşama | İş | Durum |
|---|---|---|
| 0 | Karar: kapsam, TC, QR, hosting | ✅ bitti |
| **1** | **Veri modeli (MySQL + doküman)** | **✅ bitti** |
| **2** | **Ortak katman: `Auth`, `Db`, Türkçe yardımcılar, girdi doğrulama, Türkçe hata** | **✅ bitti (42/42 test)** |
| **3** | **Çekirdek: Dönem → Bölge → Müşteri → Hayvan → Hisse → Ödeme** | **✅ bitti (26/26 test)** |
| **4** | **Operasyon: Kesim planı → Et dağıtımı → Teslim** | **✅ bitti (20/20 test)** |
| **5** | **Raporlar + Muhasebe + girişli QR etiket** | **✅ bitti (28/28 test)** |
| **6** | **Kullanıcı yönetimi + yetki matrisi testleri** | **✅ bitti (81/81 test)** |
| **7** | **Frontend — 11 modül, sıfır bağımlılık** | **✅ yazıldı (~3.050 satır)** |
| **8** | **ProFreeHost'ta gerçek DB doğrulaması + yayın** | **✅ CANLIDA (2026-12-02)** |

**Durum: canlıda çalışıyor — 15 tablo, 64 rota, 220 yerel test + 31/31 canlı duman testi**

## Frontend

Sıfır bağımlılık — React/Vite/Tailwind **yok**, saf HTML + CSS + JS.

```
app/public/
├── index.html
├── css/app.css      ~700 satır  tasarım sistemi
└── js/
    ├── core.js      ~330  API istemcisi, oturum, biçim, modal
    ├── views.js     ~560  Genel Bakış, Müşteriler, Hayvanlar
    ├── views2.js    ~470  Hisseler, Ödeme, Kesim, Dağıtım
    ├── views3.js    ~600  Muhasebe, Bölgeler, Raporlar, Kullanıcılar, Dönem
    └── app.js       ~380  giriş, kabuk, menü, yönlendirme
```

Giriş ekranı gerçek tarayıcıda doğrulandı (masaüstü + mobil, yatay taşma yok, JS hatası 0).
**İç ekranlar canlı DB olmadığı için render edilerek test edilmedi.**

> **Güvenlik:** yönlendirici varsayılan olarak giriş zorunlu kılar; yalnız `/saglik` ve `/giris`
> açıktır. `tests/rota-guvenligi.php` bunu kalıcı olarak denetler.

## Klasör düzeni

```
yeni-kurban/
├── README.md
├── .gitignore
├── docs/
│   ├── 01-veri-modeli.md        ← kararlar ve gerekçeler
│   ├── 02-hosting-kvkk.md       ← ProFreeHost sınırları + KVKK/ticari ileti
│   └── 03-asama2-ortak-katman.md ← test sonuçları ve bulunan hatalar
├── db/
│   ├── 01-schema.sql            ← Postgres REFERANS (kullanılmayacak)
│   └── 02-schema-mysql.sql      ← ★ KULLANILACAK şema
├── deploy/
│   └── .htaccess                ← → /htdocs/.htaccess
├── app/
│   ├── config/
│   │   ├── config.php           ← sır yok
│   │   └── config.example.local.php
│   ├── src/
│   │   ├── Config.php  Db.php   Tr.php  Tc.php
│   │   ├── V.php       Auth.php Audit.php Api.php  AppError.php
│   └── api/
│       └── index.php            ← tek giriş noktası
└── tests/
    ├── run.php                  ← 42 birim testi
    └── php-test.ini             ← yerel mbstring/openssl açan ini
```

## Testleri çalıştırma

```powershell
cd C:\Users\user\isler\yeni-kurban
php -c tests\php-test.ini tests\run.php             # 42 test — temel katman
php -c tests\php-test.ini tests\yetki.php           # 26 test — yetki + iş kuralları
php -c tests\php-test.ini tests\dagitim.php         # 20 test — aşama zinciri
php -c tests\php-test.ini tests\qr.php              # 28 test — QR üretici
php -c tests\php-test.ini tests\yetki-matrisi.php   # 55 test — rol × işlem matrisi
php -c tests\php-test.ini tests\rota-guvenligi.php  # 26 test — rota koruması
php -c tests\php-test.ini tests\odeme.php           # 23 test — ayrı ödeme ucu
```

### Canlı duman testi (gerçek sunucu)

```powershell
# 1) giriş yap, token al
powershell -File deploy\site-dogrula.ps1 -Yol /api/giris -Yontem POST -GovdeDosya govde.json

# 2) uçtan uca akışı çalıştır (bölge → müşteri → hayvan → hisse → ödeme → rapor)
powershell -File deploy\smoke-test.ps1 -Jeton <token>
```

`site-dogrula.ps1` ProFreeHost'un `aes.js` çerez duvarını çözer; düz `curl` bu sitede
000/HTML döner. `-Jeton` ile Bearer başlığı gönderilir, `-GovdeDosya` gövdeyi **bayt
olarak** yollar (PowerShell 5.1 Türkçe karakterleri bozmasın diye).

Toplam **220/220 geçiyor**.

## Dürüst sınır

**Canlıda doğrulanan (2026-12-02):** şema (15 tablo + 3 trigger), giriş, uçtan uca akış
(bölge → müşteri → hayvan → hisse → ödeme → rapor → etiket → TC çözme → kullanıcı),
`audit_log` silinemezliği. Duman testi: 31/31.

**Hâlâ doğrulanmayan:**

- Tarayıcıda **iç ekranların** görsel/etkileşim testi (giriş ekranı dışında)
- QR'ın **gerçek telefonla** taranması
- `saha` / `muhasebe` rollerinin **canlı** yetki testi (yerelde 55 test var)
- Excel/PDF dışa aktarma, makbuz (yok)

## Kritik teknik notlar

1. **MySQL'de RLS yok.** Yetki `Auth::scope()` sınıfında merkezîleşmeli; sorgu başına elle filtre
   yazmak unutulmaya açıktır. Yetki matrisi: `docs/02-hosting-kvkk.md` §4.
2. **Şifreleme PHP'de.** `openssl_encrypt` AES-256-GCM; anahtar `config.local.php` (repoda yok).
3. **Tanıtım mesajı filtresi zorunlu:** `ticari_ileti_izni=1 AND ticari_ileti_geri_at IS NULL
   AND iys_durum <> 'ret'`. Bu filtre aşılamaz; her gönderim `message_log`'a yazılır.
4. **Yedek bizim işimiz.** Ücretsiz planda otomatik yedek yok; uygulama içi JSON yedek + phpMyAdmin.
5. **Sunucu MariaDB 11.4.** MySQL'den iki noktada ayrılıyor (ikisi de canlıda patladı):
   - FK'si `ON DELETE SET NULL` olan kolon `CHECK` kısıtında **kullanılamaz** (hata 1901)
   - FK kolonları ile ana tablo kolonlarının **collation'ı birebir aynı** olmalı (hata 150)
   Ayrıntı: `db/02-schema-mysql.sql` başlığı.
6. **`Authorization` başlığı hostingte düşüyor.** `.htaccess` içindeki
   `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` satırı **silinemez** —
   silinirse tarayıcıdan hiçbir giriş çalışmaz.

## Kurallar

- Şifre, anahtar, tüketici sırrı **repoya yazılmaz**; `.env` / `config.local.php` kullanılır.
- Hiçbir ekran kişisel veriyi anonim erişime açmaz.
- Silme ve anonimleştirme **admin onayı** ister; `audit_log`'a yazılır.
- Veritabanı değişikliği her zaman **tam yedek + geri dönüş planı** ile yapılır.
- Şema değiştiğinde `docs/` aynı turda güncellenir.

## Doğrulama durumu

`db/02-schema-mysql.sql` **çalıştırılmadı**. Sözdizimi gözden geçirildi, gerçek MySQL üzerinde test
edilmedi. ProFreeHost'un MySQL sürümü doğrulanmadan `CHECK` kısıtlarına güvenilmemeli.
