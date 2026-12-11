# Aşama 4 — Kesim Planlama ve Et Dağıtımı

Tarih: 2026-12-01 · PHP 8.3.36

## Modüller

| Dosya | İçerik |
|---|---|
| `app/src/Slaughter.php` | Kesim planı CRUD + tamamla/iptal + **7 aşamalı dağıtım zinciri** + teslim |
| `app/api/routes-asama4.php` | 9 rota |

### Uç noktalar

```
KESİM     GET  /kesim-planlari          POST /kesim-planlari
          GET  /kesim-planlari/{id}
          POST /kesim-planlari/{id}/tamamla
          POST /kesim-planlari/{id}/iptal
DAĞITIM   GET  /dagitim                 GET  /dagitim/asamalar
          POST /dagitim/{id}/asama
          POST /dagitim/{id}/teslim
```

## 7 aşamalı zincir

| # | Kod | Ekran etiketi |
|---|---|---|
| 1 | `Kesimhane` | Kesimhane |
| 2 | `Parcalama` | Parçalama |
| 3 | `Paketleme` | Paketleme |
| 4 | `KesimhanedenTeslim` | Kesimhaneden Teslim Edildi |
| 5 | `DagitimBolgesineVerildi` | Dağıtım Bölgesine Verildi |
| 6 | `SurucuAldi` | Sürücü Aldı |
| 7 | `TeslimEdildi` | Teslim Edildi |

### Kurallar

| Kural | Nasıl |
|---|---|
| **Geri gitmek yasak** | Aşama indeksi karşılaştırılır; `yeni < mevcut` → 422 + mevcut aşama mesajda |
| **Atlayarak ileri serbest** | Kesimhane → Paketleme olur (acil durumlar) |
| **TeslimEdildi doğrudan seçilemez** | `asama` ucuyla değil, `teslim` ucuyla yapılır (alıcı zorunlu) |
| **Teslim alıcı zorunlu** | `recipient` en az 2 karakter |
| **Çift teslim engeli** | `distributions.share_id` PRIMARY KEY |
| **Teslim = tek işlem** | `distributions` INSERT + `stage='TeslimEdildi'` aynı transaction |
| **Saha yalnız kendi bölgesi** | `yetkiKontrol()` → `region_id` karşılaştırması |
| **Geçmiş dönem salt okunur** | `Periods::yazmaZorunlu()` |
| **Plan tamamlanınca** | Hayvanlar `Kesildi`, satılmış hisseler `Kesimhane → Parcalama` |

## Doğrulama

### 1. Sözdizimi
```
15/15 PHP dosyası php -l → OK
```

### 2. Testlerin tamamı

| Test dosyası | Sonuç |
|---|---|
| `tests/run.php` (temel katman) | **42/42** |
| `tests/yetki.php` (yetki + iş kuralları) | **26/26** |
| `tests/dagitim.php` (aşama zinciri) | **20/20** |
| **TOPLAM** | **88/88 ✅** |

### 3. HTTP rota testi

| Rota | Beklenen | Sonuç |
|---|---|---|
| `GET /kesim-planlari` | 401 | ✅ |
| `GET /dagitim` | 401 | ✅ |
| `GET /dagitim/asamalar` | 401 | ✅ |
| `GET /kesim-planlari/{id}` | 401 (rota var) | ✅ |

## Dürüst sınırlar

| Konu | Durum |
|---|---|
| **Gerçek MySQL testi** | **YAPILMADI** — makinede MySQL sunucusu yok |
| **CRUD akışı canlı DB'de** | Doğrulanmadı |
| **Transaction atomikliği** | Kod doğru yazıldı, canlıda test edilmedi |
| Frontend | Yok (Aşama 3b) |

## Projenin durumu

| Aşama | Durum |
|---|---|
| 0 Karar | ✅ |
| 1 Veri modeli | ✅ |
| 2 Ortak katman | ✅ 42 test |
| 3 Çekirdek modüller | ✅ 26 test |
| 4 Kesim + dağıtım | ✅ 20 test |
| 5 Rapor/muhasebe/QR | ⬜ sırada |
| 6 Kullanıcı yönetimi | ⬜ |
| 7 Frontend + E2E + yayın | ⬜ |

**Backend %75 tamam.** 34 API rotası, 88 test, 0 başarısız.
