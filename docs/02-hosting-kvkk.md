# 02 — Hosting (ProFreeHost) ve KVKK / Ticari İleti Modeli

Karar tarihi: 2026-12-01

---

## 1. Hosting: ProFreeHost neler veriyor, neler vermiyor

| Var | Yok / sınır |
|---|---|
| PHP 8.x | **PostgreSQL yok** → şema MySQL'e çevrildi (`db/02-schema-mysql.sql`) |
| MySQL / MariaDB + phpMyAdmin | **Satır bazlı güvenlik (RLS) yok** → yetki PHP'de |
| Apache + `.htaccess` | Shell / cron güvenilir değil (ücretsiz plan) |
| FTP (`ftpupload.net`, web kökü `/htdocs`) | Dosya boyutu sınırı (≈10 MB/dosya) |
| Ücretsiz SSL | Yedekleme otomatik değil → kendi yedek betiğimiz |

### Bunun pratik sonuçları

1. **Yetkilendirme tamamen PHP'de.** Postgres'teki RLS'in koruması yok. Bu yüzden tek bir
   `Auth::scope()` sınıfı yazılacak; her sorgu oradan bölge filtresi alacak. Sorgu başına elle
   `WHERE region_id = ?` yazmak unutulmaya açıktır.
2. **Şifreleme uygulama tarafında.** MySQL'de `pgcrypto` yok. `openssl_encrypt` (AES-256-GCM)
   PHP'de yapılacak; anahtar `config.local.php` içinde, repoda değil.
3. **Yedek bizim işimiz.** Günlük `mysqldump` alternatifi: panelden SQL dışa aktarma + uygulama içi
   JSON yedek ekranı. Ücretsiz planın cron'unu kullanmıyoruz; sahip manuel tetikler veya
   uygulama açılışında "yedek alınmadı" uyarısı çıkar.
4. **Uyku modu riski.** Ücretsiz hostingler kullanılmayan siteleri askıya alabilir. Kurban süreci
   yılda birkaç hafta yoğun; yılın geri kalanında site boş kalır → askıya alınma riski.
   **Öneri:** yayın öncesi ücretli plana geçiş değerlendirilsin ya da ayda bir kontrol edilsin.

### 1.1 Canlıda öğrenilenler (2026-12-02)

Gerçek sunucuda ölçülen, **tasarımı etkileyen** üç bulgu:

| Bulgu | Ölçüm | Sonuç |
|---|---|---|
| Sunucu **MariaDB 11.4.14** (MySQL değil) | `SELECT VERSION()` | CHECK + FK kuralları MySQL'den farklı — bkz. aşağıda |
| **`Authorization` başlığı PHP'ye ulaşmıyor** | `$_SERVER` içinde `HTTP_X_DENEME` var, `HTTP_AUTHORIZATION` yok | `.htaccess`'e `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` **zorunlu** |
| `/api/*` yanıtları **`aes.js` çerez duvarı** arkasında | Düz `curl` 000/HTML döner | Sunucu testi `deploy/site-dogrula.ps1` ile (çerezi AES-CBC ile çözer) |

**MariaDB kısıtları (şemaya işlendi):**

1. **Hata 1901:** Bir kolon `ON DELETE SET NULL` yabancı anahtarda kullanılıyorsa
   **`CHECK` kısıtında referans verilemez**. Etkilenen: `users.region_id`, `shares.customer_id`.
   Çözüm: FK `ON DELETE RESTRICT` yapıldı (uygulama zaten silmeyi engelliyordu).
2. **Hata 150:** FK kolonları ile ana tablo kolonlarının **charset ve collation'ı birebir aynı**
   olmalı. Üç tabloda `COLLATE` eksikti → 5 tablo oluşmadı. Kural: **her tablo**
   `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci` ile biter.

> Bunlar "yerelde test geçti" ile yakalanamaz. `deploy/smoke-test.ps1` (31 kontrol)
> her yayın öncesi çalıştırılmalı.

---

## 2. TC kimlik no — saklama kararı

**Sahip kararı:** tutulacak; süre **sabit değil** (aynı müşteriler yıllar sonra da geliyor);
anonimleştirme **admin onaylı**.

Bunun şema karşılığı:

| Alan | Rol |
|---|---|
| `tc_enc` VARBINARY | AES-256-GCM şifreli değer |
| `tc_hash` CHAR(64) | `sha256(tc + pepper)` → tekrar kontrolü şifre çözmeden |
| `tc_son2` CHAR(2) | Listede `••••••••42` gösterimi |
| `kvkk_aydinlatma_at` | Aydınlatma metni gösterildiği an |
| `anonymized_at` | Admin anonimleştirdiğinde damga |
| `is_archived` | Artık çalışılmıyor ama silinmedi |

**Neden sabit süre yok:** Müşteri 2027'de aldı, 2030'da tekrar gelecek; kaydı silmek iş kaybı.
Bu yüzden **süre yerine ölçüt** kullanıyoruz:

- `is_archived = 1` ve `last_interaction_at` **5 yıldan eski** → anonimleştirme **öneri listesine** düşer.
- Anonimleştirme **otomatik çalışmaz**; admin listeden seçip onaylar.
- Onaylandığında silinenler: `tc_enc`, `tc_hash`, `tc_son2`, `phone`, `address`, `notes`.
  Kalanlar: müşteri adı, bölge, satış/ödeme geçmişi (muhasebe için gerekli).
- İşlem `audit_log`'a `musteri_anonimlestir` olarak yazılır, geri alınamaz.

> Hukuki not: "5 yıl" bir **öneridir**, hukuki görüş değildir. Ticari defter ve vergi mevzuatı
> (10 yıl) muhasebe kayıtlarını kapsar; kişisel verilerin saklanması ayrı değerlendirilir.
> Nihai süre ve metin için hukuk uzmanı onayı gerekir.

---

## 3. Tanıtım ve duyuru mesajları — asıl kritik konu

Sahip: *"aynı müşteriler gelecek yıllarda da geliyor, tanıtım ve duyuru mesajı için"*.

Bu, KVKK'dan **bağımsız ikinci bir mevzuat** demek: **6563 sayılı Elektronik Ticaretin
Düzenlenmesi Hakkında Kanun** ve **Ticari İletişim ve Ticari Elektronik İletiler Hakkında Yönetmelik**.

Özet gereklilikler (hukuki görüş değil, uyulması gereken çerçeve):

| Gereklilik | Sistemdeki karşılığı |
|---|---|
| **Önceden açık rıza** (opt-in) | `ticari_ileti_izni` + `ticari_ileti_izni_at` |
| Rızanın **kanıtlanabilir** olması | `audit_log` + `message_log.consent_state` |
| **Her mesajda ret hakkı** | Geri çekme: `ticari_ileti_geri_at`, `ticari_ileti_izni=0` |
| **İYS kaydı** (İleti Yönetim Sistemi) | `iys_durum` (`yok/beklemede/kayitli/ret`) |
| Hizmet iletisi ≠ tanıtım iletisi | Sipariş/teslim bilgisi rıza gerektirmez; kampanya gerektirir |

### Tasarım kararı

Sistem **iki ayrı ileti türü** tanır:

1. **Hizmet iletisi** (sipariş, ödeme, teslim, kesim bilgisi) — rıza gerekmez, her müşteriye gidebilir.
2. **Tanıtım/duyuru iletisi** (yeni dönem kampanyası, fiyat duyurusu) — **yalnız**
   `ticari_ileti_izni = 1` **ve** `ticari_ileti_geri_at IS NULL` **ve** `iys_durum <> 'ret'` olanlara.

Toplu gönderim ekranı bu filtreyi **zorunlu** uygular; filtreyi aşmanın yolu yoktur.
Her gönderim `message_log`'a yazılır: kime, hangi kanaldan, gönderim anındaki rıza durumu.
Bu kayıt, olası bir şikâyette **kanıt** işlevi görür.

### Yapılması gerekenler (sahip tarafı)

- [ ] Aydınlatma metni + açık rıza metni (hukuk onayı)
- [ ] İYS'ye kayıt (marka/işletme adına) — **zorunlu**
- [ ] Mesaj şablonlarında "çıkmak için X yazın" bilgisi
- [ ] Rıza toplama yöntemi: WhatsApp'tan gelen "evet" kaydı, form, sözlü onay + kayıt

> **Sistem tarafı bunu teknik olarak destekler; hukuki uygunluğu sağlamaz.**
> İzin metinleri ve İYS kaydı sahibin sorumluluğundadır.

---

## 4. Yetki matrisi (PHP katmanında uygulanacak)

MySQL'de RLS olmadığı için bu tablo **kodun sözleşmesidir**:

| Modül | admin | muhasebe | saha |
|---|---|---|---|
| Dönem yönetimi | tam | — | — |
| Bölgeler | tam | görüntüle | kendi bölgesinin sürücüleri |
| Müşteriler | tam | görüntüle + düzenle | **yalnız kendi bölgesi** |
| TC kimlik (tam değer) | **yalnız admin** | ✗ | ✗ |
| Hayvanlar | tam | görüntüle | görüntüle + hisse sat |
| Hisseler | tam | ödeme durumu | kendi bölgesi |
| Ödemeler | tam | tam | ✗ |
| Muhasebe | tam | tam | ✗ |
| Kesim planı | tam | görüntüle | görüntüle |
| Et dağıtımı + teslim | tam | görüntüle | **aşama + teslim** |
| Raporlar | tam | tam | kendi bölgesi |
| Kullanıcılar | tam | ✗ | ✗ |
| Toplu tanıtım mesajı | tam | ✗ | ✗ |
| Denetim izi | tam | ✗ | ✗ |

---

## 5. Yedekleme stratejisi (ücretsiz plan)

| Katman | Yöntem | Sıklık |
|---|---|---|
| Veritabanı | Uygulama içi "JSON yedek indir" ekranı | Haftalık, manuel |
| Veritabanı | phpMyAdmin → Export (SQL) | Dönem kapanışında |
| Yedek saklama | `yeni-kurban\yedek\` (repoya girmez) + harici disk | — |
| Geri yükleme | Uygulama içi "yedekten yükle" + SQL içe aktarma | Test edilmiş olmalı |

Uygulama açılışında son yedek tarihi 7 günden eskiyse **uyarı bandı** gösterilir.

---

## 6. Açık kalanlar

1. ProFreeHost'un MySQL sürümü (8.0 / MariaDB 10.x) — paneldan doğrulanmalı. `CHECK` kısıtları
   MariaDB 10.2+ ve MySQL 8.0.16+ sürümlerinde uygulanır; daha eskisinde PHP doğrulaması tek savunma olur.
2. Ücretsiz planda **cron** çalışıp çalışmadığı (yedek + anonimleştirme önerisi için).
3. İYS kaydı yapıldı mı? (yapılmazsa toplu tanıtım mesajı gönderilemez)
4. Aydınlatma ve açık rıza metinleri hukuk onayından geçti mi?
