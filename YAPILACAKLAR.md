# YAPILACAKLAR — yeni-kurban

> **Bu dosya, sistemi canlıya almak için yapılacakları sırayla tutar.**
> Her adımı bitirdiğinde `[ ]` → `[x]` yap. Yanına tarih yaz.
> Son güncelleme: **2026-12-02**

---

## DURUM ÖZETİ

| Bölüm | Durum |
|---|---|
| Backend (64 rota, 220 test) | ✅ bitti — **canlıda da doğrulandı** |
| Frontend (12 ekran, ~3.050 satır) | ✅ yazıldı — tarayıcıda iç ekran testi sende |
| Veritabanı şeması | ✅ **uygulandı** — 15 tablo + 3 trigger |
| **Dosyalar sunucuda** | ✅ **yüklendi** |
| **Site canlı** | ✅ `https://ckurban.liveblog365.com` |
| **Veritabanı bağlantısı** | ✅ **ok** |
| **İlk admin** | ✅ `akif@anadolu.edu.tr` — giriş doğrulandı |
| **Aktif dönem** | ✅ **2027 Kurban Bayramı** |
| **Uçtan uca duman testi** | ✅ **31/31 geçti**, test verisi silindi |
| **Ayrı ödeme ucu (D1)** | ✅ bitti + canlıda doğrulandı |

**Durum:** Sistem **çalışıyor**. Yapılacaklar: tarayıcıdan giriş (A8), QR'ın telefonla
taranması (B), güvenlik doğrulamaları (C), eksik geliştirmeler (D).

---

## A. YAYINA ALMA

### A1. ProFreeHost veritabanı — ✅ TAMAM (2026-12-02)

| Alan | Değer |
|---|---|
| Veritabanı | `ezyro_43590784_kurban` |
| Kullanıcı | `ezyro_43590784` |
| Host | `sql204.ezyro.com` → `192.168.0.174` (iç ağ) |
| Parola | `gizli\PROFREHOST.md`'de |

- [x] Veritabanı oluşturuldu
- [x] Bilgiler gizli klasöre kaydedildi
- [ ] **MySQL sürümünü not al:** phpMyAdmin → ana sayfa → "Sunucu Sürümü"
      → **8.0.16 veya üstü olmalı** (yoksa `CHECK` kısıtları çalışmaz)

> ⚠️ `sql204.ezyro.com` iç ağ adresine çözülüyor, port 3306 dışarıdan kapalı.
> MySQL'e **yerelden bağlanılamaz** — bu hosting tasarımı. Testler sunucudaki PHP ile yapılır.

### A1b. FTP — ✅ TAMAM (2026-12-02)

**FTP şifresi:** `gizli\PROFREHOST.md` içinde (şifre bu dosyaya yazılmaz).
Güncel durum: FTP **vPanel parolasıyla** açılıyor (`230 OK`, 2026-12-02 14:30).

- [x] FTP bağlantısı kuruldu (`230 OK`)
- [x] Web kökü **`/htdocs`** doğrulandı
- [x] Dosyalar yüklendi (34 dosya)

### A1c. MySQL kimlik doğrulaması — ✅ TAMAM (2026-12-02 14:34)

**Eski durum (2026-12-02 sabah):** `1045 Access denied` — şifre reddediliyordu.

**Şimdiki durum:** Bağlantı **kuruluyor**.

```
GET /api/saglik → {"ok":true,"db":"ok","dbHata":null,"php":"8.4.28","tc":"hazir"}
logs/hata.log   → [42S02] Table 'ezyro_43590784_kurban.users' doesn't exist
```

- [x] Kimlik doğrulama geçiyor (`db":"ok"`)
- [x] `ezyro_43590784` kullanıcısı `ezyro_43590784_kurban` veritabanına yetkili
- [x] `gizli\config.local.php` içindeki `db.pass` sunucudakiyle aynı (yeniden yüklemeye gerek yok)
- [x] 1045 hataları logda **12:05'te bitti**; sonraki hata türü "tablo yok"

> **Kalan tek engel:** şema yüklenmedi (A3). 42S02 = tablo yok, kimlik sorunu değil.
> Not: FTP parolası da artık **vPanel parolasıyla aynı** (`PROFREHOST.md`'deki eski FTP notu geçersiz).

### A2. TC şifreleme anahtarları — ✅ TAMAM (2026-12-02)

- [x] `TC_ENCRYPTION_KEY` üretildi (32 bayt base64, doğrulandı)
- [x] `TC_HASH_PEPPER` üretildi (64 karakter hex, doğrulandı)
- [x] `gizli\config.local.php` içine yazıldı
- [ ] **Ayrı bir yere yedekle** (şifre yöneticisi / yazılı kasa)

> ⚠️ Bu iki değer kaybolursa kayıtlı TC'ler bir daha çözülemez.

### A3. Şemayı veritabanına yükle — ✅ TAMAM (2026-12-02 15:20)

phpMyAdmin yerine **tek kullanımlık geçici PHP betiği** ile uygulandı
(yükle → çalıştır → **betik ve SQL dosyası sunucudan silindi**, artık erişilemez).

- [x] `db/02-schema-mysql.sql` uygulandı: **23/23 ifade, 0 hata**
- [x] **15 tablo** oluştu (eksik yok)
- [x] 3 trigger çalışıyor — `audit_log` **silinemiyor ve değiştirilemiyor** (canlıda test edildi)
- [x] Sunucu sürümü: **MariaDB 11.4.14** (MySQL değil)

**Beklenen tablolar (15):** `periods`, `regions`, `region_drivers`, `users`, `sessions`,
`customers`, `animals`, `shares`, `payments`, `slaughter_plans`, `slaughter_plan_animals`,
`distributions`, `accounting`, `message_log`, `audit_log` — **hepsi var.**

> **MariaDB uyum düzeltmeleri şemaya işlendi** (bkz. "Bulunan hatalar" bölümü):
> `ON DELETE SET NULL` + `CHECK` çakışması ve eksik `COLLATE` yüzünden ilk denemede
> 8 tablo oluşmamıştı.

### A4. İlk admin kullanıcısı — ✅ TAMAM (2026-12-02 15:27)

- [x] Admin oluşturuldu ve **canlı giriş doğrulandı** (`POST /api/giris` → 200)
- [x] `users` tablosunda kayıt doğrulandı (`role = admin`, `is_active = 1`)

| Alan | Değer |
|---|---|
| E-posta | `akif@anadolu.edu.tr` |
| Şifre | `gizli\PROFREHOST.md` → "İlk Admin Kullanıcısı" |
| Rol | `admin` (tam yetki) |
| `must_change_password` | **0** — doğrudan giriş |

> ⚠️ Şifre sohbete yazıldı; kalıcı kullanıma geçmeden değiştir.

### A5. Sunucu yapılandırması — ✅ TAMAM (2026-12-02)

Dosya: `C:\Users\user\isler\gizli\config.local.php`

- [x] `debug` = **false**
- [x] `base_url` = `https://ckurban.liveblog365.com`
- [x] `db.host` = `sql204.ezyro.com`
- [x] `db.name` = `ezyro_43590784_kurban`
- [x] TC anahtarları yerleştirildi
- [x] `php -l` → geçerli
- [x] **`db.pass` doğru** — canlıda bağlantı kuruluyor (`db:"ok"`)
- [x] Sunucuya yüklendi: `app/config/config.local.php` (uzak dosya okundu, değerler yerinde)

### A6. Dosyaları yükle — ✅ TAMAM (2026-12-02)

- [x] Yayın paketi oluşturuldu (`gizli\yayin\`, 34 dosya)
- [x] Tüm PHP dosyaları `php -l` doğrulandı
- [x] `/htdocs`'a yüklendi
- [x] `index.html`, `css/`, `js/`, `app/`, `.htaccess` yerinde

### A7. Sağlık kontrolü — ✅ DB TARAFI TAMAM (2026-12-02 14:34)

`https://ckurban.liveblog365.com/api/saglik` sonucu:

```json
{"ok":true,"db":"ok","dbHata":null,"php":"8.4.28","tc":"hazir","zaman":"2026-12-02 14:34:07"}
```

- [x] Site açılıyor
- [x] PHP 8.4.28 çalışıyor
- [x] TC anahtarı okunuyor
- [x] **`db` = "ok"** — bağlantı kuruluyor
- [ ] Tablolar yok → A3 (şema) → A4 (admin) → A8

### A8. İlk giriş — ⚠️ API İLE DOĞRULANDI, TARAYICI SENDE

- [x] `POST /api/giris` → **200**, dönen kullanıcı `role: admin`
- [x] `/api/ben` token ile **200**
- [ ] **Tarayıcıdan** `https://ckurban.liveblog365.com` aç
- [ ] `akif@anadolu.edu.tr` + `gizli\PROFREHOST.md`'deki şifre ile gir
- [ ] Panele girmeli

> Not: `must_change_password = 0` → zorunlu şifre değiştirme ekranı **çıkmaz**.
> İstersen panelden kendin değiştir.

### A9. İlk dönemi aç — ✅ TAMAM (2026-12-02 15:50)

- [x] Dönem açıldı: **2027 Kurban Bayramı** (`year = 2027`, aktif)
- [x] UTF-8 doğrulandı: veritabanında `2027 Kurban Bayramı` (bozulma yok)

### A10. İlk gerçek veri (duman testi) — ✅ 31/31 GEÇTİ (2026-12-02 16:10)

`deploy\smoke-test.ps1` ile **gerçek MySQL/MariaDB üzerinde** uçtan uca:

- [x] Bölge ekle (`GOKMEYDAN`) → 200
- [x] Aynı bölgeyi tekrar ekle → **422 "zaten var"**
- [x] Müşteri ekle (ad, telefon, bölge) → 200
- [x] TC'li müşteri ekle + `?tc=1` ile **TC çözüldü** → `10000000146`
- [x] Hayvan ekle: BBAS, `TR-01-2027`, satış 210.000 → hisse fiyatı **30.000**
- [x] Hisse sat (0 ödeme) → durum `Bekliyor`
- [x] **Ayrı ödeme ucu (D1):** 10.000 → `Kismi`, 20.000 → `Odendi`
- [x] Tam ödenmiş hisseye ödeme → **409**; olmayan hisse → **404**; geçersiz yöntem → **422**
- [x] Raporlar: özet, borçlular, ödeme hareketleri (**2 kayıt**), muhasebe, dağıtım
- [x] Etiket → aşama `Kesimhane`
- [x] Kullanıcı oluştur (saha + bölge) → 200; bölgesiz saha → **422**
- [x] Jetonsuz `/api/musteriler` → **401**
- [x] **Test verisi tamamen silindi** (bölge/müşteri/hayvan/hisse/ödeme/muhasebe/kullanıcı = 0)

> Test verisi ASCII adlarla girildi (konsol kodlaması yüzünden). Türkçe karakter
> saklama ayrıca dönem adıyla doğrulandı — bozulma yok.

### A11. Canlıda bulunan ve DÜZELTİLEN hatalar (2026-12-02)

Bu hatalar yerelde görünmüyordu; ancak **gerçek MariaDB + gerçek tarayıcı** ile çıktı.
Hepsi düzeltildi ve sunucuya yüklendi.

| # | Hata | Etki | Düzeltme |
|---|---|---|---|
| 1 | `Authorization` başlığı sunucuda **düşüyordu** | Tarayıcıdan **hiçbir giriş çalışmazdı** (her istek 401) | `.htaccess` → `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` |
| 2 | MariaDB hata **1901**: FK'si `ON DELETE SET NULL` olan kolon `CHECK`'te kullanılamaz | `users` ve `shares` tabloları **hiç oluşmadı** | İki FK `ON DELETE RESTRICT` yapıldı (uygulama zaten silmeyi engelliyor) |
| 3 | Eksik `COLLATE=utf8mb4_turkish_ci` (3 tablo) | MariaDB hata **150**: 5 tablo FK kuramadı | Üç tabloya collation eklendi |
| 4 | Kod `ticari_ileti_izin_at` diyordu, şema `ticari_ileti_izni_at` | `/api/musteriler` **500** | Kod şemaya uyduruldu (4 yer) |
| 5 | `disariya()` `tc_enc`'i siliyor, sonra çözülmeye çalışılıyordu | Admin **TC'yi hiç göremiyordu** | `tc_enc` silinmeden önce saklanıyor |
| 6 | `/musteriler/anonim-adaylar` rotası `/musteriler/{id}`'den sonra tanımlıydı | Uç **404** dönüyordu | Sabit rota yukarı taşındı |
| 7 | `/dagitim` listesi `price`/`paid_amount` döndürmüyordu | Hisseler ekranında **fiyat boş** | SQL'e iki kolon eklendi |
| 8 | Ayrı ödeme ucu yoktu | Sonradan tahsilat girilemiyordu | **D1** eklendi (`POST /dagitim/{id}/odeme`) |

> **Ders:** Bu proje için "yerelde test geçti" yeterli değil. MariaDB, MySQL'den
> CHECK/FK davranışında ayrılıyor; paylaşımlı hosting de `Authorization` başlığını
> kesebiliyor. `deploy\smoke-test.ps1` bunları yakalamak için var.

---

## B. QR'IN GERÇEKTEN OKUNDUĞUNU DOĞRULA (kritik)

QR üreticisi **hiç gerçek telefonla taranmadı**.

- [ ] PowerShell aç:

```powershell
cd C:\Users\user\isler\yeni-kurban
php -c tests\php-test.ini tests\qr-png.php "https://ckurban.liveblog365.com/etiket/TEST" qr-deneme
```

- [ ] Oluşan `qr-deneme.svg` veya `qr-deneme.ppm` dosyasını aç
- [ ] **Telefonun kamerasıyla tara**
- [ ] Ekranda `https://ckurban.liveblog365.com/etiket/TEST` yazısı çıkmalı

> **Çıkmıyorsa dur.** Etiket basma. Bana söyle, QR'ı düzeltelim.

- [ ] Panelden gerçek bir hissenin etiketini aç, QR'ı telefonla tara
- [ ] Giriş yapmamışken aynı adresi aç → **401 / giriş ekranı** görmeli

---

## C. GÜVENLİK DOĞRULAMALARI (yayından önce)

- [ ] Çıkış yap, girişsiz `/api/musteriler` aç → **401**
- [ ] Girişsiz `/api/etiket/herhangi-bir-id` aç → **401**
- [ ] Yanlış şifreyle 5 kez gir → **kilit** mesajı
- [ ] `saha` rolünde kullanıcı oluştur, gir:
      - [ ] Yalnız kendi bölgesinin müşterileri
      - [ ] Ödeme Takibi + Muhasebe menüde **yok**
      - [ ] TC maskeli
- [ ] `muhasebe` rolünde gir:
      - [ ] Kullanıcılar menüde yok
      - [ ] TC göremiyor
- [ ] phpMyAdmin → `audit_log` → işlemler kayıtlı mı?
- [ ] `audit_log`'dan satır silmeyi dene → **hata vermeli**

---

## D. EKSİK GELİŞTİRMELER (öncelik sırasıyla)

### D1. Ayrı ödeme kaydı ucu — ✅ TAMAM (2026-12-02)

Ödeme eskiden yalnız hisse satışı sırasında kaydediliyordu. Sonradan tahsilat girilebiliyor.

- [x] `POST /dagitim/{id}/odeme` ucu eklendi (`Animals::odemeEkle()` → `odemeKaydet()`)
- [x] Frontend `odemeFormu()` bu uca bağlandı (borçlu listesi + kalan otomatik dolu)
- [x] Test: kısmi ödeme → `Kismi`, tam ödeme → `Odendi`, aşım → 422 (23 test, `tests/odeme.php`)
- [x] **Sunucuya yüklendi (2026-12-02)** — 4 dosya, SHA-256 uzak=yerel doğrulandı
- [x] Canlı doğrulama: `POST /api/dagitim/<uuid>/odeme` jetonsuz → **401**, uydurma yol → **404**

### D2. Excel / PDF dışa aktarma

- [ ] Borçlu listesi Excel
- [ ] İşlem listesi Excel
- [ ] Makbuz PDF

### D3. Makbuz

- [ ] Ödeme sonrası yazdırılabilir makbuz
- [ ] Makbuz no üretimi

### D4. Toplu tanıtım mesajı ekranı

- [ ] Tanıtım listesi (`GET /tanitim-listesi` hazır)
- [ ] WhatsApp hazır mesaj bağlantısı
- [ ] Her gönderim `message_log`'a
- [ ] **İYS kaydı yapılmadan açılmamalı**

### D5. Anonimleştirme ekranı

- [ ] `GET /musteriler/anonim-adaylar` hazır, ekran yok

### D6. Küçük işler

- [ ] Kullanıcı davet e-postası
- [ ] Ekran okuyucu (a11y) testi
- [ ] 11 modülün görsel karşılaştırması

---

## E. YAYIN ÖNCESİ SON KONTROL

- [ ] `config.php` içinde `debug` = **false**
- [ ] `config.local.php` **repoda değil**
- [ ] `logs/` yazılabilir (`logs/hata.log` oluşmalı)
- [ ] `/tests/run.php` → **403**
- [ ] `/app/config/config.local.php` → **403**
- [ ] Veritabanı yedeği alındı
- [ ] İlk admin şifresi güçlü

---

## F. KAYIT

| Tarih | Ne yapıldı |
|---|---|
| 2026-12-01 | Backend tamam (63 rota, 197 test) |
| 2026-12-01 | Frontend yazıldı (12 ekran, ~3.050 satır) |
| 2026-12-01 | Şema yazıldı (MySQL, 15 tablo) |
| 2026-12-02 | Veritabanı bilgileri alındı, TC anahtarları üretildi |
| 2026-12-02 | FTP çözüldü, dosyalar `/htdocs`'a yüklendi (şifre: `gizli\PROFREHOST.md`) |
| 2026-12-02 | **Site canlı:** `ckurban.liveblog365.com` — PHP 8.4.28, TC hazır |
| 2026-12-02 | **DB bağlantısı 1045** — MySQL şifresi bekleniyor |
| 2026-12-02 | **D1 bitti:** ayrı ödeme ucu + frontend + 23 test (toplam 220/220) |
| 2026-12-02 | D1 **sunucuya yüklendi** (4 dosya, SHA-256 eşleşti) — rota canlıda 401 korumalı |
| 2026-12-02 | **MySQL kimlik doğrulaması çözüldü:** `/api/saglik` → `db:"ok"`; kalan tek engel tablo yokluğu |
| 2026-12-02 | **Şema uygulandı:** 15 tablo + 3 trigger, 23/23 ifade hatasız (MariaDB 11.4.14) |
| 2026-12-02 | **Admin oluşturuldu:** `akif@anadolu.edu.tr` — giriş 200 |
| 2026-12-02 | **8 canlı hata bulundu ve düzeltildi** (Authorization, MariaDB CHECK/FK, kolon adı, TC, rota sırası, fiyat) |
| 2026-12-02 | **Dönem açıldı:** 2027 Kurban Bayramı |
| 2026-12-02 | **Duman testi 31/31** — test verisi silindi, veritabanı temiz |
| | |
| | |

---

## G. HATA ÇIKARSA NE GÖNDERECEKSİN

1. **Ekran görüntüsü** (tam ekran, hata görünür)
2. **Tarayıcı konsolu** — F12 → Console → kırmızı satırlar
3. **Sunucu durumu** — `https://ckurban.liveblog365.com/api/saglik` çıktısı
4. Varsa `/htdocs/logs/hata.log` içeriği

---

*Bu dosya `yeni-kurban\YAPILACAKLAR.md`. Sistem canlıya alındıkça güncellenir.*
