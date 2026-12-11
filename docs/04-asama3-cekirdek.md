# Aşama 3 — Çekirdek Modüller

Tarih: 2026-12-01 · PHP 8.3.36

## Modüller

| Dosya | İçerik |
|---|---|
| `app/src/Repo.php` | Sayfalama, kapsam uygulama (`Auth::scope`), `bulVeya404`, güvenli `LIKE` arama |
| `app/src/Periods.php` | Dönem listele/aç/detay + **tek aktif dönem** + **geçmiş dönem salt okunur** |
| `app/src/Regions.php` | Bölge CRUD + sürücü ekle/sil + Türkçe "Baş Harf Büyük" + tekrar kontrolü |
| `app/src/Customers.php` | Müşteri CRUD + **TC şifreli** + **KVKK** + **ticari ileti rızası** + anonimleştirme |
| `app/src/Animals.php` | Hayvan CRUD + **hisse satışı** + hisse iptali + ödeme kaydı + muhasebe |
| `app/api/routes-asama3.php` | 25 rota |

### Uç noktalar

```
DÖNEM     GET  /donemler              POST /donemler
          GET  /donem/aktif           GET  /donemler/{id}
BÖLGE     GET  /bolgeler              POST /bolgeler
          GET  /bolgeler/{id}         PUT  /bolgeler/{id}
          DELETE /bolgeler/{id}
          POST /bolgeler/{id}/suruculer
          DELETE /bolgeler/{id}/suruculer/{surucu}
MÜŞTERİ   GET  /musteriler            POST /musteriler
          GET  /musteriler/{id}?tc=1  PUT  /musteriler/{id}
          DELETE /musteriler/{id}     POST /musteriler/{id}/arsiv
          GET  /musteriler/anonim-adaylar
          POST /musteriler/{id}/anonimlestir
          GET  /tanitim-listesi
HAYVAN    GET  /hayvanlar             POST /hayvanlar
          GET  /hayvanlar/{id}        PUT  /hayvanlar/{id}
          DELETE /hayvanlar/{id}
          POST /hayvanlar/{id}/hisse-sat
          DELETE /hayvanlar/{id}/hisse/{no}
```

## Uygulanan iş kuralları

| Kural | Nerede | Nasıl |
|---|---|---|
| Aynı anda tek aktif dönem | `Periods::ac()` | transaction içinde öncekini kapatır |
| Geçmiş dönem salt okunur | `Periods::yazmaZorunlu()` | hayvan/hisse yazma reddedilir (403) |
| Bölge adı tekrarı | `Regions::ekle/guncelle` | `Tr::key()` ile normalize + DB kontrolü |
| Türkçe Baş Harf Büyük | `Regions::ekle` | `Tr::title()`, "ince kum" → "İnce Kum" |
| **TC düz metin yok** | `Customers` | `Tc::encode()` → `tc_enc`/`tc_hash`/`tc_son2` |
| **TC yalnız admin** | `Customers::ekle/guncelle`, rota | `Auth::tcGorebilirMi()` |
| **TC görüntüleme kaydı** | `Customers::detay($tc=1)` | `Audit::yaz('tc_goruntule')` |
| **TC tekrarı engeli** | `Tc::exists()` | `hmac` hash karşılaştırması (şifre çözmeden) |
| **Ticari ileti filtresi** | `Customers::tanitimListesi()` | `izni=1 AND geri_at IS NULL AND iys<>'ret'` |
| Rıza geri çekme damgası | `Customers::guncelle()` | `ticari_ileti_geri_at` otomatik |
| Anonimleştirme onayı | `Customers::anonimlestir()` | `onay:true` olmadan 422 |
| Küçükbaş hisse = 1 | `Animals::ekle()` | KBAS + share_count≠1 → 422 |
| Hisse fiyatı türetilmiş | Şema (`GENERATED`) | elle yazılamaz |
| Boş hisseye satış | `Animals::hisseSat()` | `customer_id IS NULL` kontrolü |
| Çift satış engeli | `Animals::hisseSat()` | zaten satılmışsa 409 |
| Fazla ödeme | `Animals::hisseSat()` | `paid > price` → 422 |
| Teslim başlamış hisse iptal edilemez | `Animals::hisseIptal()` | `stage` kontrolü |
| Alış → muhasebe gideri | `Animals::ekle()` | otomatik `accounting` kaydı |
| Ödeme → muhasebe geliri | `Animals::odemeKaydet()` | otomatik `accounting` kaydı |
| Saha yalnız kendi bölgesi | `Auth::scope()` + `Regions`/`Customers` | hem sorgu hem yazma kontrolü |
| Saha bölgesi yok → hiç görmez | `Auth::scope()` | `AND 1 = 0` |

## Doğrulama (gerçekten çalıştırıldı)

### 1. Sözdizimi
```
14/14 PHP dosyası php -l → OK
```

### 2. Yetki ve iş kuralları testi — `tests/yetki.php`
```
GEÇTİ: 26   KALDI: 0
```
Kapsam: bölge kapsamı (5), rol hiyerarşisi (4), **6563 tanıtım filtresi 7 senaryo**,
hayvan iş kuralları (7), para biçimi (3).

### 3. HTTP rota testi (`php -S 127.0.0.1:8899`)

| Rota | Beklenen | Sonuç |
|---|---|---|
| `GET /hayvanlar` | 401 | ✅ |
| `GET /musteriler` | 401 | ✅ |
| `POST /hayvanlar` | 401 | ✅ |
| `POST /bolgeler` | 401 | ✅ |
| `GET /tanitim-listesi` | 401 | ✅ |
| `GET /musteriler/anonim-adaylar` | 401 | ✅ |
| `DELETE /bolgeler/{id}/suruculer/{id}` | rota var (404 değil) | ✅ (503 DB yok, rota eşleşti) |

**Hiçbir testte HTTP 500 sızmadı.**

## Dürüst sınırlar

| Konu | Durum |
|---|---|
| **Gerçek MySQL testi** | **YAPILMADI.** Makinede MySQL sunucusu yok (`mysql`/`mysqld` bulunamadı, yalnız PDO sürücüsü var). |
| Gerçek veri ile CRUD | Test edilmedi — DB bağlantısı gerekiyor |
| Transaction davranışı | Kod yazıldı, canlı DB'de doğrulanmadı |
| `GENERATED` kolon (`share_price`) | Şemada tanımlı, MySQL sürümüne bağlı (8.0.16+) |
| Frontend | Henüz yok (Aşama 3b) |

**Bu yüzden Aşama 3 "kod tamam, canlı DB doğrulaması bekliyor" durumundadır.**
ProFreeHost'ta `config.local.php` doldurulup şema çalıştırıldığında gerçek test yapılabilir.

## Sırada

**Aşama 3b:** Frontend — ekranların yeniden yazımı (11 modül, mevcut tasarım dili).
**Aşama 4:** Kesim planı → Et dağıtımı → Teslim.
