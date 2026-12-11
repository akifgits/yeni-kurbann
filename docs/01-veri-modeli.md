# 01 — Veri Modeli ve Karar Gerekçeleri

Bu belge, `db/01-schema.sql` dosyasındaki yapının **neden** böyle olduğunu anlatır.
Şema değişirse bu belge de güncellenir; ikisi ayrışmamalıdır.

---

## 1. İki katmanlı veri

Kurban organizasyonu her yıl tekrar eder ama bazı bilgiler yıldan bağımsızdır.

| Kalıcı (yıllar boyu korunur) | Dönemlik (her yıl sıfırdan) |
|---|---|
| `regions` (bölgeler) | `periods` (dönemin kendisi) |
| `region_drivers` (sürücüler) | `animals` (hayvanlar) |
| `customers` (müşteriler) | `shares` (hisseler) |
| `profiles` (kullanıcılar) | `payments` (ödemeler) |
| | `slaughter_plans` + `slaughter_plan_animals` |
| | `distributions` |
| | `accounting` |

**Neden:** Her yıl 300 müşterinin telefonunu yeniden girmek hem iş yükü hem hata kaynağıdır.
Müşteri bir kez girilir; 2027'de de 2028'de de aynı kayıt kullanılır, geçmişi görünür.

---

## 2. TC kimlik no — nasıl saklanıyor

Düz metin **asla** saklanmıyor. Üç alan birlikte çalışıyor:

| Alan | İçerik | Amaç |
|---|---|---|
| `tc_enc` (bytea) | AES-256-GCM ile şifrelenmiş TC | Gerektiğinde gösterim |
| `tc_hash` (text) | `sha256(tc + uygulama_tuzu)` | Aynı TC iki kez girilmesin (şifre çözmeden) |
| `tc_son2` (text) | Son 2 hane | Listede "•••••••42" gösterimi |

**Anahtar nerede:** `TC_ENCRYPTION_KEY` ve `TC_HASH_PEPPER` ortam değişkenlerinde. Veritabanında,
kodda, repoda **yok**. Anahtar yoksa TC yazılamaz; sistem çalışmaya devam eder (TC alanı boş kalır).

**Kim görebilir:** Yalnız `admin`. Her görüntüleme `audit_log`'a `action='tc_goruntule'` olarak yazılır.
Arayüz varsayılan olarak `tc_son2` gösterir; tam değer "Göster" tıklamasıyla ve kayıtla açılır.

**Saklama süresi:** `customers.retention_until`. Süre dolunca bir iş (cron/manuel komut) şu alanları
temizler: `tc_enc`, `tc_hash`, `tc_son2`, `phone`, `address` → `anonymized_at` işaretlenir.
Müşteri kaydı ve geçmiş satış/ödeme istatistiği **kalır** (anonim).

**Neden böyle:** Şifreleme anahtarı olmadan veritabanı yedeği tek başına işe yaramaz. Sızıntı hâlinde
TC'ler okunamaz, ama muhasebe ve rapor verisi korunur.

---

## 3. Teslimat durumu — tek kaynak

Önceki sistemde iki yerde tutuluyordu (`shares.delivery_status` + `distributions.status`) ve
ayrışma riski vardı. Yeni modelde:

- **`shares.stage`** tek gerçektir: `Kesimhane → Parcalama → Paketleme → KesimhanedenTeslim →
  DagitimBolgesineVerildi → SurucuAldi → TeslimEdildi`
- **`distributions`** yalnız kapanış kaydıdır: `recipient`, `delivered_at`, `method`, `delivered_by`.
  Durum alanı **yok**.

**Kural:** `distributions` satırı varsa `shares.stage` zorunlu olarak `TeslimEdildi` olmalıdır.
Bu tutarlılık uygulama katmanında tek işlemde (transaction) sağlanır.

---

## 4. Hisseler

- `share_count` hayvanın kaç hisseye bölündüğü (büyükbaş genelde 7, küçükbaş 1).
- `share_price` **hesaplanan** alandır (`sale_price / share_count`); elle girilmez, ayrışamaz.
- `unique (animal_id, share_no)` → aynı hisse iki kez satılamaz.
- Boş hisse: `customer_id is null` **ve** `price = 0` **ve** `paid_amount = 0` (kısıt ile garanti).
- `paid_amount <= price` kısıtı fazla tahsilatı engeller.

---

## 5. Dönem (period) kuralları

- `periods_year_unique` → aynı yıl iki dönem açılamaz.
- `periods_single_active` kısmi indeksi → **aynı anda yalnız bir aktif dönem**.
- Geçmiş dönem salt okunur: uygulama katmanı `is_active = false` iken yazmayı reddeder.
  (Veritabanı seviyesinde trigger ile de pekiştirilebilir — aşama 6'da eklenecek.)
- Yeni dönem açılınca: `animals`, `shares`, `payments`, `slaughter_*`, `distributions`, `accounting`
  boş başlar; `regions`, `customers`, `profiles` korunur.

---

## 6. Roller ve erişim

| Rol | Kapsam |
|---|---|
| `admin` | Tam yetki + kullanıcı yönetimi + TC görüntüleme + denetim izi |
| `muhasebe` | Müşteri düzenleme, ödeme/muhasebe tam, silme yok, TC görmez |
| `saha` | Yalnız kendi bölgesi: müşteri, hisse satışı, **dağıtım aşaması + teslim** |

`saha` rolü bölgesiz olamaz (kısıt). Bölge izolasyonu hem uygulamada hem RLS'te uygulanır.

---

## 7. QR / etiket

**Karar (2026-12-01):** QR etiketi **dağıtım ekibi** içindir, müşteriye verilmez.

- QR bağlantısı: `/etiket/<share_id>` → **giriş zorunlu**.
- Giriş yapan kullanıcı yalnız yetkili olduğu hisseyi görür (RLS).
- Gösterilen: küpe no, tür, hisse no, aşama, kesimhane, bölge, alıcı adı/telefon/adresi.
- **Anonim erişim yok.** Önceki sistemdeki `grant execute … to anon` kaldırıldı.
- TC ve tutar hiçbir koşulda gösterilmez.

**Neden:** Etiket fiziksel olarak dolaşır; fotoğrafı çekilebilir, çöpe atılabilir. Anonim erişim
müşteri adı+telefon+adresini herkese açık hâle getiriyordu.

---

## 8. Denetim izi

`audit_log` şu işlemlerde yazılır:

| İşlem | `action` |
|---|---|
| TC tam değerini görüntüleme | `tc_goruntule` |
| Müşteri silme / anonimleştirme | `musteri_sil` / `musteri_anonimlestir` |
| Hisse satışı ve iptali | `hisse_satis` / `hisse_iptal` |
| Ödeme ekleme / silme | `odeme_ekle` / `odeme_sil` |
| Dönem açma / kapatma | `donem_ac` / `donem_kapat` |
| Kullanıcı ekleme / rol değiştirme | `kullanici_ekle` / `rol_degistir` |

Kayıtlar **silinemez ve değiştirilemez** (trigger ile). `before`/`after` alanları JSONB'dir;
hassas değerler (TC, telefon) maskelenerek yazılır.

---

## 9. Önceki sistemden alınan 11 düzeltme

| # | Eski sorun | Yeni çözüm |
|---|---|---|
| V1 | Anonim QR müşteri adı/telefon/adres sızdırıyordu | QR girişli, `anon` hibesi kaldırıldı |
| V2 | Ham DB hatası kullanıcıya gidiyordu | Girdi doğrulama + Türkçe hata katmanı (aşama 2) |
| V3 | `regions.name` unique değildi | `regions_name_unique` (lower/trim) |
| V4 | TC düz metin bulutta | `tc_enc` + `tc_hash` + `tc_son2`, anahtar env'de |
| V5 | `profiles.region_id` FK sonradan ekleniyordu | Şemada satır içi tanımlı |
| V6 | Durum iki yerde tutuluyordu | Tek kaynak `shares.stage` |
| V7 | 7 admin, denetim izi yok | `audit_log` + rol disiplini |
| V8 | Sunucu fonksiyonlarında hız sınırı yok | Aşama 2'de API katmanına eklenecek |
| V9 | Müşteri no dönemler arası karışıyordu | `no` yalnız dahili kimlik; müşteriye gösterilmez |
| V10 | `views.jsx` 119 KB tek dosya | Modül başına ayrı dosya (aşama 3) |
| V11 | Bölgesiz müşteri mümkündü | `region_id not null` |

---

## 10. Açık konular (onay bekliyor)

1. **Backend seçimi** — veri modeli üç seçenekle de çalışır:
   - (a) Supabase (Postgres + Auth) + `/api` katmanı → hızlı, mevcut deneyim
   - (b) Kendi sunucu + Postgres → tam kontrol, TC anahtarı sunucuda
   - (c) Kendi sunucu + SQLite → en basit, tek makine; çok kullanıcı için zayıf
2. **Saklama süresi** — TC/telefon için kaç yıl? (öneri: dönem kapanışından +5 yıl, ticari defter süresi)
3. **Anonimleştirme** — otomatik (zamanlanmış) mı, admin onaylı mı?
