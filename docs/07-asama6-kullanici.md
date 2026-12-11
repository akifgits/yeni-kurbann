# Aşama 6 — Kullanıcı Yönetimi ve Yetki Matrisi

Tarih: 2026-12-01 · PHP 8.3.36

## Modüller

| Dosya | İçerik |
|---|---|
| `app/src/Users.php` | Kullanıcı CRUD, şifre sıfırlama, devre dışı bırakma, kilit açma, menü izni |
| `app/api/routes-asama6.php` | 10 rota |

### Uç noktalar

```
GET    /kullanicilar                        GET  /kullanicilar/{id}
POST   /kullanicilar                        PUT  /kullanicilar/{id}
POST   /kullanicilar/{id}/sifre-sifirla     POST /kullanicilar/{id}/devre-disi
POST   /kullanicilar/{id}/aktiflestir       POST /kullanicilar/{id}/kilit-ac
POST   /kullanicilar/{id}/oturumlari-kapat  GET  /menu-tanimlari
```

## ⚠️ Bulunan ve düzeltilen kritik güvenlik açığı

### Sorun

`/etiket/{shareId}` (ve `/qr`, `/yazdir`) ucu **`Auth::require()` çağırmıyordu**.
Kimlik kontrolü olmadığı için DB sorgusu **anonim istekte de çalışıyordu**:

```
GET /api/etiket/<uuid>  →  HTTP 503 (DB yok)   ← kimlik kontrolü ATLANDI
```

Gerçek DB olsaydı: **QR'ı gören herkes müşteri adı + telefon + adresi okuyabilirdi.**
Bu tam olarak eski sistemdeki (V1) açığın tekrarı olurdu.

### Kök neden

Kimlik kontrolü her rota gövdesine **elle** yazılmıştı. Bir rota yazılırken unutulunca
koruma sessizce kayboluyor — hata vermiyor, çalışmaya devam ediyor.

### Çözüm — merkezî koruma (savunma derinliği)

`Api` yönlendiricisi artık **varsayılan olarak giriş zorunlu**:

```php
if (!$r['acik']) {
    Auth::require();     // rota gövdesinde unutulsa bile çalışır
}
```

Açık rota **yalnız** `true` bayrağıyla işaretlenir:

```php
$api->get('/saglik', fn() => ..., true);      // AÇIK
$api->post('/giris', fn() => ..., true);      // AÇIK
// diğer 61 rota → varsayılan KAPALI
```

### Doğrulama (canlı HTTP)

| Rota | Önce | Sonra |
|---|---|---|
| `GET /saglik` | 200 | **200** ✅ (kasıtlı açık) |
| `GET /etiket/{id}` | **503 (açık!)** | **401** ✅ |
| `GET /etiket/{id}/qr` | — | **401** ✅ |
| `GET /hayvanlar` | 401 | 401 ✅ |
| `POST /donemler` | 401 | 401 ✅ |
| `GET /kullanicilar` | 401 | 401 ✅ |

## Güvenlik kuralları

| Kural | Uygulama |
|---|---|
| **Saha bölgesiz olamaz** | `role='saha'` + `region_id=null` → 422 |
| **Son admin korunur** | Tek admin'in rolü düşürülemez / devre dışı bırakılamaz |
| **Kendi rolünü düşüremez** | Admin kendini `muhasebe` yapamaz |
| **Kendini silemez** | Kendi hesabını devre dışı bırakamaz |
| **Rol değişince oturumlar kapanır** | Yeni yetki bir sonraki girişte geçerli |
| **Şifre sıfırlamada tüm oturumlar kapanır** | + `must_change_password=1` |
| **Menü izni beyaz liste** | Bilinmeyen anahtar → 422 |
| **Denetim izi** | Ekle/rol değiştir/şifre sıfırla/devre dışı/kilit aç → hepsi loglanır |
| **Silme yok** | Kullanıcı **devre dışı bırakılır** (denetim izi bozulmasın) |

## Yetki matrisi (test edildi)

| İşlem | admin | muhasebe | saha |
|---|:---:|:---:|:---:|
| Dönem açma | ✅ | ❌ | ❌ |
| Bölge yönetimi | ✅ | ❌ | ❌ |
| Sürücü ekleme | ✅ | ❌ | ✅ (kendi bölgesi) |
| Müşteri düzenleme | ✅ | ✅ | ❌ |
| Müşteri ekleme | ✅ | ❌ | ✅ |
| **TC görme** | ✅ | ❌ | ❌ |
| Hayvan ekleme | ✅ | ❌ | ❌ |
| Hisse satışı | ✅ | ❌ | ✅ |
| Hisse iptali | ✅ | ❌ | ❌ |
| Ödeme girme | ✅ | ✅ | ❌ |
| Muhasebe | ✅ | ✅ | ❌ |
| Kesim planlama | ✅ | ❌ | ❌ |
| Dağıtım aşaması | ✅ | ❌ | ✅ |
| Teslim | ✅ | ❌ | ✅ |
| Raporlar | ✅ | ✅ | ✅ (kendi bölgesi) |
| Kullanıcı yönetimi | ✅ | ❌ | ❌ |
| Toplu tanıtım | ✅ | ❌ | ❌ |
| Anonimleştirme | ✅ | ❌ | ❌ |
| Denetim izi | ✅ | ❌ | ❌ |

### Menü görünürlüğü

| Rol | Görünen menü |
|---|---|
| admin | **11** (tümü) |
| muhasebe | **10** (Kullanıcılar hariç) |
| saha | **8** (Ödeme, Muhasebe, Kullanıcılar hariç) |

## Doğrulama

| Test dosyası | Sonuç |
|---|---|
| `tests/run.php` | 42/42 |
| `tests/yetki.php` | 26/26 |
| `tests/dagitim.php` | 20/20 |
| `tests/qr.php` | 28/28 |
| **`tests/yetki-matrisi.php`** | **55/55** |
| **`tests/rota-guvenligi.php`** | **26/26** |
| **TOPLAM** | **197/197 ✅** |

### `rota-guvenligi.php` ne kontrol ediyor

| Kontrol | Amaç |
|---|---|
| Toplam rota 60+ | Rotalar kayıtlı |
| **Yalnız 2 rota açık** | Beyaz liste: `/saglik`, `/giris` |
| 14 kritik uç açık **değil** | Etiket, müşteri, hayvan, kullanıcı, muhasebe… |
| `Api::calistir()` `Auth::require()` içeriyor | Merkezî kontrol var |
| Varsayılan `acik=false` | Yeni rota otomatik korumalı |
| Desen eşleşmesi | `/x/{id}` fazla bölümü yakalamaz |

> Bu test **kalıcı bir güvenlik ağıdır**: biri yeni bir rota ekleyip `true` yazmazsa
> veya `Auth` çağırmayı unutursa, test kırılır.

## Dürüst sınırlar

| Konu | Durum |
|---|---|
| **Gerçek MySQL** | **YAPILMADI** — sunucu yok |
| Gerçek giriş + oturum akışı | Test edilmedi (DB gerekir) |
| E-posta gönderimi (davet) | **Yok** — admin geçici şifreyi elle iletir |
| İki faktörlü doğrulama | Yok |
| Şifre politikası | Yalnız uzunluk (8+); karmaşıklık kuralı yok |
| Frontend | Yok |

## Bilinçli kararlar

1. **Kullanıcı silme yok, devre dışı var.** Denetim izindeki `actor_id` FK'si kırılmasın.
2. **E-posta gönderimi yok.** ProFreeHost ücretsiz planda SMTP güvenilir değil; admin geçici şifreyi
   WhatsApp/telefonla iletir. Kullanıcı ilk girişte değiştirmek zorunda.
3. **Rol değişince oturum kapanır.** Yetki yükseltme/düşürme anında etkili olmalı; eski jetonla
   eski yetkiler kullanılamaz.

## Projenin durumu

| Aşama | Durum |
|---|---|
| 0-6 | ✅ tamam |
| 7 Frontend + E2E + yayın | ⬜ sırada |

**Backend %95 — 63 rota, 197/197 test, 26 PHP dosyası.**
