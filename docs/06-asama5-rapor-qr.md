# Aşama 5 — Raporlar, Muhasebe ve Girişli QR Etiket

Tarih: 2026-12-01 · PHP 8.3.36

## Modüller

| Dosya | İçerik |
|---|---|
| `app/src/Reports.php` | Özet KPI, bölge özeti, işlem listesi, borçlular, ödeme hareketleri, muhasebe |
| `app/src/Qr.php` | **Saf PHP QR üretici** — dış servis yok, dış bağımlılık yok |
| `app/api/routes-asama5.php` | 12 rota (rapor + muhasebe + etiket) |

### Uç noktalar

```
RAPOR     GET /rapor/ozet                GET /rapor/bolgeler
          GET /rapor/islemler            GET /rapor/borclular
          GET /rapor/odeme-hareketleri
MUHASEBE  GET /muhasebe                  POST /muhasebe
          DELETE /muhasebe/{id}
ETİKET    GET /etiket/{shareId}          ← GİRİŞLİ
          GET /etiket/{shareId}/qr       ← SVG, girişli
          GET /etiket/{shareId}/yazdir   ← yazdırılabilir HTML
```

## QR kararı — üçüncü taraf servisi kaldırıldı

**Eski sistemde:** `api.qrserver.com` adresine hisse ID'si gönderiliyordu (dışarı veri).
**Yeni sistemde:** QR **sunucuda, saf PHP ile** üretiliyor. Hiçbir ağ isteği yok.

| Özellik | Değer |
|---|---|
| Mod | Byte (UTF-8 uyumlu) |
| Hata düzeltme | **M** (15%) |
| Sürüm | 1-10 (21×21 … 57×57, ~214 bayt) |
| Çıktı | SVG (XSS riski yok, harici kaynak yok) |
| Bağımlılık | **Yok** — saf PHP |

### Etiket içeriği

| Gösterilir | Gösterilmez |
|---|---|
| Küpe no, tür, hisse no | **TC kimlik** |
| Aşama (7 kademe) | **Tutar / ödeme** |
| Kesimhane, bölge | |
| Alıcı adı, telefon, adres (girişli) | |

**Karar uygulaması:** Etiket fiziksel dolaşır, fotoğrafı çekilebilir. Bu yüzden `etiket/{id}` ucu **giriş zorunlu**;
saha rolü yalnız **kendi bölgesinin** etiketini görebilir. Her görüntüleme `audit_log`'a yazılır.

## Doğrulama

### Testlerin tamamı

| Test dosyası | Sonuç |
|---|---|
| `tests/run.php` | 42/42 |
| `tests/yetki.php` | 26/26 |
| `tests/dagitim.php` | 20/20 |
| `tests/qr.php` | **28/28** |
| **TOPLAM** | **116/116 ✅** |

### QR testleri (28) — ne doğrulandı

| Grup | Test |
|---|---|
| Sürüm seçimi | 21×21, 25×25, büyük sürüm, aşırı veri reddi, kare matris |
| Bulucu desen | 3 köşe + ayırıcı çerçeve |
| Zamanlama | satır 6 + sütun 6 deseni |
| Karanlık modül / hizalama | (n-8,8)=1, sürüm 2 hizalama |
| **Roundtrip (kendi çözücümüz)** | "TEST", URL, Türkçe, uzun metin, özel karakter |
| SVG çıktısı | geçerli, dış kaynak yok, istenen boyut |
| **Format alanı (BCH)** | 15 bit, EC=M, maske 0-7, kalan sıfır, iki kopya aynı |

### Görsel doğrulama

QR matrisi PNG'ye çevrilip **gözle kontrol edildi** — 3 bulucu desen, hizalama deseni, karanlık modül,
zamanlama deseni yerinde. Görüntü doğru bir QR gibi görünüyor.

## Testlerin yakaladığı 4 gerçek hata (QR)

| # | Hata | Sonuç |
|---|---|---|
| 1 | Reed-Solomon jeneratöründe katsayı kayması | Düzeltildi (`array_slice(...,1)`) |
| 2 | Maske desen hücrelerine de uygulanıyordu | `$rezerve` matrisi eklendi |
| 3 | **Format alanı bit sırası yanlış** — (8,0)=d14 yerine (0,8)=d14 yazılmıştı | Standarda göre yeniden yazıldı |
| 4 | **Sürüm 5 EC parametresi yanlış** — EC/blok 24 değil **26**, veri 86 değil **82** | Tablo düzeltildi |

> 3 ve 4 numaralı hatalar QR'ı **hiçbir okuyucunun çözemeyeceği** hâle getiriyordu.
> Bu testler olmadan etiketler basılsa boşa giderdi.

## Dürüst sınırlar

| Konu | Durum |
|---|---|
| **Gerçek telefonla tarama** | **YAPILMADI.** Sistemde QR okuyucu yok (zbar/cv2/ZXing yok). |
| Kendi çözücümüz | Üreticinin tersi olduğu için bazı hataları yakalayamaz (ortak yanılgı) |
| Bağımsız doğrulama | Format alanı BCH kontrolü **bağımsız** (standart sabitlerle) |
| **Gerçek MySQL** | **YAPILMADI** — sunucu yok |
| Frontend | Yok |

**Etiket basılmadan önce:** `tests/qr-png.php` ile PNG üretip telefonla **mutlaka** taranmalı.
Komut:
```powershell
php -c tests/php-test.ini tests/qr-png.php "https://SITENIZ/etiket/TEST" cikti
# cikti.ppm veya cikti.svg dosyasını aç, telefonla oku
```

## Projenin durumu

| Aşama | Durum |
|---|---|
| 0 Karar | ✅ |
| 1 Veri modeli | ✅ |
| 2 Ortak katman | ✅ 42 test |
| 3 Çekirdek modüller | ✅ 26 test |
| 4 Kesim + dağıtım | ✅ 20 test |
| 5 Rapor/muhasebe/QR | ✅ **28 test** |
| 6 Kullanıcı yönetimi | ⬜ sırada |
| 7 Frontend + E2E + yayın | ⬜ |

**Backend %85 — 46 API rotası, 116/116 test, 24 PHP dosyası.**
