-- ============================================================
-- ÇATI Kurban — Veri Modeli (v2) — MySQL 8.0+ / MariaDB 10.4+
-- Hedef: ProFreeHost (PHP 8 + MySQL, phpMyAdmin)
-- Tarih: 2026-12-01
--
-- NEDEN MySQL: ProFreeHost paylaşımlı hosting Postgres sunmuyor.
-- Postgres sürümü (db/01-schema.sql) yalnız REFERANS olarak duruyor.
--
-- ÖNEMLİ FARKLAR (Postgres → MySQL)
--  • RLS YOK. Yetkilendirme %100 PHP API katmanında yapılır.
--    Bu yüzden her sorgu "WHERE region_id = ?" gibi filtrelerle yazılmalı.
--    (Aşama 2'de tek bir yetki sınıfı: Auth::scope())
--  • UUID uygulama tarafında üretilir (PHP: ramsey/uuid veya random_bytes).
--  • Şifreleme uygulama tarafında (openssl AES-256-GCM), anahtar config.local.php'de.
--  • Tarihler DATETIME; uygulama Europe/Istanbul saat diliminde yazar.
--  • CHECK kısıtları MySQL 8.0.16+ / MariaDB 10.2+ tarafından uygulanır;
--    daha eski sürümde sessizce yok sayılır → PHP tarafında da doğrulanır.
--
-- ⚠ MariaDB UYUMLULUĞU (2026-12-02, canlıda doğrulandı — MariaDB 11.4.14)
--  • MariaDB hata 1901: FOREIGN KEY'i ON DELETE SET NULL olan bir kolon
--    CHECK kısıtında KULLANILAMAZ. Bu yüzden:
--      users.region_id   : SET NULL → RESTRICT
--      shares.customer_id: SET NULL → RESTRICT
--    (Uygulama zaten "hissesi olan müşteri silinemez" ve "kullanıcısı olan bölge
--     silinemez" kurallarını uyguluyor; davranış değişmiyor, DB de aynı fikri
--     paylaşıyor.) MySQL 8'de SET NULL + CHECK çalışır ama taşınabilirlik için
--    tek sürüm tutuluyor.
--  • MariaDB hata 150: FOREIGN KEY kolonları ile ana tablo kolonlarının
--    charset VE collation'ı BİREBİR aynı olmalı. Bu yüzden TÜM tablolar
--    COLLATE=utf8mb4_turkish_ci ile biter. Yeni tablo eklerken bunu atlama.
-- ============================================================

SET NAMES utf8mb4;
SET time_zone = '+03:00';

-- ------------------------------------------------------------
-- 1) DÖNEM
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS periods (
  id            CHAR(36)     NOT NULL PRIMARY KEY,
  name          VARCHAR(120) NOT NULL,
  year          SMALLINT     NOT NULL,
  is_active     TINYINT(1)   NOT NULL DEFAULT 0,
  started_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_at     DATETIME     NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

  -- Yalnız bir dönem aktif olabilir: 1 veya NULL (NULL'lar çoklu olabilir)
  active_slot   TINYINT GENERATED ALWAYS AS (IF(is_active = 1, 1, NULL)) STORED,

  UNIQUE KEY uq_periods_year (year),
  UNIQUE KEY uq_periods_active (active_slot),
  CONSTRAINT ck_periods_year CHECK (year BETWEEN 2000 AND 2100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 2) BÖLGE (kalıcı)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS regions (
  id         CHAR(36)    NOT NULL PRIMARY KEY,
  name       VARCHAR(60) NOT NULL,
  notes      TEXT        NULL,
  created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,

  name_norm  VARCHAR(60) GENERATED ALWAYS AS (LOWER(TRIM(name))) STORED,
  UNIQUE KEY uq_regions_name (name_norm)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS region_drivers (
  id         CHAR(36)    NOT NULL PRIMARY KEY,
  region_id  CHAR(36)    NOT NULL,
  name       VARCHAR(80) NOT NULL,
  phone      VARCHAR(24) NULL,
  created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_drivers_region (region_id),
  CONSTRAINT fk_drivers_region FOREIGN KEY (region_id)
    REFERENCES regions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 3) KULLANICI (PHP oturumlu; Supabase Auth yok)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id                  CHAR(36)     NOT NULL PRIMARY KEY,
  email               VARCHAR(160) NOT NULL COLLATE utf8mb4_general_ci,
  password_hash       VARCHAR(255) NOT NULL,   -- password_hash(), bcrypt
  full_name           VARCHAR(120) NULL,
  role                ENUM('admin','muhasebe','saha') NOT NULL DEFAULT 'saha',
  region_id           CHAR(36)     NULL,
  allowed_menus       JSON         NULL,       -- rol dışı kişiye özel menü
  is_active           TINYINT(1)   NOT NULL DEFAULT 1,
  must_change_password TINYINT(1)  NOT NULL DEFAULT 0,
  failed_attempts     SMALLINT     NOT NULL DEFAULT 0,
  locked_until        DATETIME     NULL,
  last_login_at       DATETIME     NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

  UNIQUE KEY uq_users_email (email),
  KEY idx_users_role (role),
  CONSTRAINT fk_users_region FOREIGN KEY (region_id)
    REFERENCES regions(id) ON DELETE RESTRICT,
  -- Saha rolü mutlaka bir bölgeye bağlı olmalı
  CONSTRAINT ck_users_saha_region CHECK (role <> 'saha' OR region_id IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- Oturum tablosu (PHP session yerine DB tabanlı; çok sunucu/denetim için)
CREATE TABLE IF NOT EXISTS sessions (
  id          CHAR(64)  NOT NULL PRIMARY KEY,   -- hash(token)
  user_id     CHAR(36)  NOT NULL,
  created_at  DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at  DATETIME  NOT NULL,
  ip          VARBINARY(16) NULL,
  user_agent  VARCHAR(255) NULL,
  KEY idx_sessions_user (user_id),
  KEY idx_sessions_exp (expires_at),
  CONSTRAINT fk_sessions_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 4) MÜŞTERİ (kalıcı) — TC + KVKK + ticari ileti rızası
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS customers (
  id            CHAR(36)     NOT NULL PRIMARY KEY,
  no            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,  -- dahili sıra (müşteriye gösterilmez)
  name          VARCHAR(120) NOT NULL,
  phone         VARCHAR(24)  NULL,
  phone2        VARCHAR(24)  NULL,      -- ikinci telefon
  address       TEXT         NULL,
  region_id     CHAR(36)     NOT NULL,
  ref_name      VARCHAR(120) NULL,      -- referans: müşteriyi kim getirdi / kimi tanıyor
  notes         TEXT         NULL,
  vekalet       TINYINT(1)   NOT NULL DEFAULT 0,

  -- TC kimlik: düz metin YOK
  tc_enc        VARBINARY(255) NULL,   -- AES-256-GCM (nonce||tag||cipher)
  tc_hash       CHAR(64)       NULL,   -- sha256(tc + pepper)
  tc_son2       CHAR(2)        NULL,   -- gösterim için

  -- KVKK aydınlatma
  kvkk_aydinlatma_at  DATETIME NULL,

  -- Ticari elektronik ileti (tanıtım/duyuru) rızası — 6563 sayılı kanun
  ticari_ileti_izni        TINYINT(1) NOT NULL DEFAULT 0,
  ticari_ileti_izni_at     DATETIME   NULL,
  ticari_ileti_geri_at     DATETIME   NULL,
  iletisim_kanallari       JSON       NULL,  -- ["sms","whatsapp","eposta"]
  iys_durum                ENUM('yok','beklemede','kayitli','ret') NOT NULL DEFAULT 'yok',
  iys_kayit_at             DATETIME   NULL,

  -- Yaşam döngüsü (süre sabit değil; müşteri yıllar boyu kalır)
  last_interaction_at  DATETIME NULL,
  is_archived          TINYINT(1) NOT NULL DEFAULT 0,
  anonymized_at        DATETIME NULL,

  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  UNIQUE KEY uq_customers_no (no),
  UNIQUE KEY uq_customers_tc (tc_hash),
  KEY idx_customers_region (region_id),
  KEY idx_customers_name (name),
  KEY idx_customers_phone (phone),
  KEY idx_customers_izni (ticari_ileti_izni, is_archived),

  CONSTRAINT fk_customers_region FOREIGN KEY (region_id)
    REFERENCES regions(id) ON DELETE RESTRICT,
  -- TC alanları ya hep dolu ya hep boş
  CONSTRAINT ck_customers_tc CHECK (
    (tc_enc IS NULL AND tc_hash IS NULL AND tc_son2 IS NULL)
    OR (tc_enc IS NOT NULL AND tc_hash IS NOT NULL AND tc_son2 IS NOT NULL)
  ),
  -- Geri çekilmişse izin 0 olmalı
  CONSTRAINT ck_customers_izin CHECK (
    ticari_ileti_geri_at IS NULL OR ticari_ileti_izni = 0
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 5) HAYVAN (dönemlik)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS animals (
  id             CHAR(36)     NOT NULL PRIMARY KEY,
  period_id      CHAR(36)     NOT NULL,
  type           ENUM('BBAS','KBAS') NOT NULL,
  tag_no         VARCHAR(40)  NOT NULL,
  breed          VARCHAR(80)  NULL,
  age            VARCHAR(40)  NULL,
  live_weight    DECIMAL(8,2) NULL,
  buy_price      DECIMAL(12,2) NOT NULL DEFAULT 0,
  sale_price     DECIMAL(12,2) NOT NULL DEFAULT 0,
  share_count    SMALLINT     NOT NULL DEFAULT 7,
  share_price    DECIMAL(12,2) GENERATED ALWAYS AS (
                   ROUND(sale_price / NULLIF(share_count, 0), 2)
                 ) STORED,
  slaughterhouse VARCHAR(120) NULL,
  status         ENUM('Bekliyor','Kesimde','Kesildi') NOT NULL DEFAULT 'Bekliyor',
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  kesim_sirasi   DECIMAL(10,2) NULL,
  hayvan_resim   LONGBLOB NULL,
  tur_detay      VARCHAR(60)   NULL,

  UNIQUE KEY uq_animals_tag (period_id, tag_no),
  KEY idx_animals_period (period_id, status),
  CONSTRAINT fk_animals_period FOREIGN KEY (period_id)
    REFERENCES periods(id) ON DELETE CASCADE,
  CONSTRAINT ck_animals_share_count CHECK (share_count BETWEEN 1 AND 28),
  CONSTRAINT ck_animals_kbas CHECK (type <> 'KBAS' OR share_count = 1),
  CONSTRAINT ck_animals_prices CHECK (buy_price >= 0 AND sale_price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 6) HİSSE (dönemlik) — teslimat durumunun TEK kaynağı: stage
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS shares (
  id             CHAR(36)     NOT NULL PRIMARY KEY,
  animal_id      CHAR(36)     NOT NULL,
  share_no       SMALLINT     NOT NULL,
  customer_id    CHAR(36)     NULL,
  price          DECIMAL(12,2) NOT NULL DEFAULT 0,
  paid_amount    DECIMAL(12,2) NOT NULL DEFAULT 0,
  payment_status ENUM('Bekliyor','Kismi','Odendi') NOT NULL DEFAULT 'Bekliyor',
  stage          ENUM('Kesimhane','Parcalama','Paketleme','KesimhanedenTeslim',
                      'DagitimBolgesineVerildi','SurucuAldi','TeslimEdildi')
                 NOT NULL DEFAULT 'Kesimhane',
  sale_date      DATE         NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

  UNIQUE KEY uq_shares_animal_no (animal_id, share_no),
  KEY idx_shares_customer (customer_id),
  KEY idx_shares_stage (stage),
  CONSTRAINT fk_shares_animal FOREIGN KEY (animal_id)
    REFERENCES animals(id) ON DELETE CASCADE,
  CONSTRAINT fk_shares_customer FOREIGN KEY (customer_id)
    REFERENCES customers(id) ON DELETE RESTRICT,
  CONSTRAINT ck_shares_no CHECK (share_no > 0),
  CONSTRAINT ck_shares_amount CHECK (price >= 0 AND paid_amount >= 0 AND paid_amount <= price + 0.01),
  -- Boş hissenin müşterisi de parası da olmaz
  CONSTRAINT ck_shares_empty CHECK (customer_id IS NOT NULL OR (price = 0 AND paid_amount = 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 7) ÖDEME (dönemlik)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS payments (
  id           CHAR(36)     NOT NULL PRIMARY KEY,
  period_id    CHAR(36)     NOT NULL,
  customer_id  CHAR(36)     NOT NULL,
  share_id     CHAR(36)     NULL,
  paid_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  amount       DECIMAL(12,2) NOT NULL,
  method       ENUM('Nakit','Havale','EFT','KrediKarti','Diger') NOT NULL,
  description  VARCHAR(255) NULL,
  collected_by CHAR(36)     NULL,
  receipt_no   VARCHAR(40)  NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  client_request_id VARCHAR(64) NULL COMMENT 'Mobil çevrimdışı kuyruk istek kimliği (yinelenen gönderim koruması)',

  UNIQUE KEY uq_payments_receipt (receipt_no),
  UNIQUE KEY uq_payments_kullanici_istek (collected_by, client_request_id),
  KEY idx_payments_customer (customer_id, paid_at),
  KEY idx_payments_period (period_id, paid_at),
  CONSTRAINT fk_payments_period FOREIGN KEY (period_id)
    REFERENCES periods(id) ON DELETE CASCADE,
  CONSTRAINT fk_payments_customer FOREIGN KEY (customer_id)
    REFERENCES customers(id) ON DELETE RESTRICT,
  CONSTRAINT fk_payments_share FOREIGN KEY (share_id)
    REFERENCES shares(id) ON DELETE SET NULL,
  CONSTRAINT fk_payments_user FOREIGN KEY (collected_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT ck_payments_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 8) KESİM PLANI (dönemlik)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS slaughter_plans (
  id             CHAR(36)     NOT NULL PRIMARY KEY,
  period_id      CHAR(36)     NOT NULL,
  planned_date   DATE         NOT NULL,
  planned_time   TIME         NULL,
  slaughterhouse VARCHAR(120) NOT NULL,
  staff          VARCHAR(160) NULL,
  status         ENUM('Planlandi','Tamamlandi','Iptal') NOT NULL DEFAULT 'Planlandi',
  completed_at   DATETIME     NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

  KEY idx_plans_period (period_id, planned_date),
  CONSTRAINT fk_plans_period FOREIGN KEY (period_id)
    REFERENCES periods(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS slaughter_plan_animals (
  plan_id   CHAR(36) NOT NULL,
  animal_id CHAR(36) NOT NULL,
  PRIMARY KEY (plan_id, animal_id),
  CONSTRAINT fk_plan_animals_plan FOREIGN KEY (plan_id)
    REFERENCES slaughter_plans(id) ON DELETE CASCADE,
  CONSTRAINT fk_plan_animals_animal FOREIGN KEY (animal_id)
    REFERENCES animals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 9) DAĞITIM KAPANIŞ KAYDI (durum taşımaz)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS distributions (
  share_id     CHAR(36)     NOT NULL PRIMARY KEY,
  recipient    VARCHAR(120) NOT NULL,
  delivered_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  method       ENUM('Elden','Kargo','Surucu','Diger') NOT NULL DEFAULT 'Elden',
  delivered_by CHAR(36)     NULL,
  note         VARCHAR(255) NULL,
  CONSTRAINT fk_dist_share FOREIGN KEY (share_id)
    REFERENCES shares(id) ON DELETE CASCADE,
  CONSTRAINT fk_dist_user FOREIGN KEY (delivered_by)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 10) MUHASEBE (dönemlik)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS accounting (
  id          CHAR(36)     NOT NULL PRIMARY KEY,
  period_id   CHAR(36)     NOT NULL,
  type        ENUM('gelir','gider') NOT NULL,
  category    VARCHAR(80)  NOT NULL,
  amount      DECIMAL(12,2) NOT NULL,
  entry_date  DATE         NOT NULL,
  description VARCHAR(255) NULL,
  source      ENUM('manuel','hisse_tahsilat','hayvan_alim') NOT NULL DEFAULT 'manuel',
  source_id   CHAR(36)     NULL,
  created_by  CHAR(36)     NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

  KEY idx_acc_period (period_id, entry_date),
  CONSTRAINT fk_acc_period FOREIGN KEY (period_id)
    REFERENCES periods(id) ON DELETE CASCADE,
  CONSTRAINT fk_acc_user FOREIGN KEY (created_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT ck_acc_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 11) İLETİ KAYDI (tanıtım/duyuru gönderimlerinin kanıtı)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS message_log (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id  CHAR(36)     NULL,
  period_id    CHAR(36)     NULL,
  channel      ENUM('sms','whatsapp','eposta') NOT NULL,
  template_key VARCHAR(60)  NULL,
  content_hash CHAR(64)     NULL,          -- mesaj metninin hash'i (metin saklanmaz)
  consent_state TINYINT(1)  NOT NULL,      -- gönderim anındaki rıza durumu (kanıt)
  sent_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_by      CHAR(36)     NULL,
  result       ENUM('hazirlandi','gonderildi','hata','reddedildi') NOT NULL DEFAULT 'hazirlandi',
  error_text   VARCHAR(255) NULL,

  KEY idx_msg_customer (customer_id, sent_at),
  KEY idx_msg_result (result, sent_at),
  CONSTRAINT fk_msg_customer FOREIGN KEY (customer_id)
    REFERENCES customers(id) ON DELETE SET NULL,
  CONSTRAINT fk_msg_period FOREIGN KEY (period_id)
    REFERENCES periods(id) ON DELETE SET NULL,
  CONSTRAINT fk_msg_user FOREIGN KEY (sent_by)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 12) DENETİM İZİ
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS audit_log (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actor_id    CHAR(36)     NULL,
  actor_email VARCHAR(160) NULL,
  action      VARCHAR(60)  NOT NULL,
  entity      VARCHAR(40)  NOT NULL,
  entity_id   VARCHAR(40)  NULL,
  before_json JSON         NULL,
  after_json  JSON         NULL,
  ip          VARBINARY(16) NULL,
  note        VARCHAR(255) NULL,

  KEY idx_audit_at (at),
  KEY idx_audit_entity (entity, entity_id),
  KEY idx_audit_action (action, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- Denetim izi silinemez / değiştirilemez
DROP TRIGGER IF EXISTS trg_audit_no_update;
DROP TRIGGER IF EXISTS trg_audit_no_delete;

CREATE TRIGGER trg_audit_no_update BEFORE UPDATE ON audit_log
FOR EACH ROW SIGNAL SQLSTATE '45000'
  SET MESSAGE_TEXT = 'audit_log kayitlari degistirilemez';

CREATE TRIGGER trg_audit_no_delete BEFORE DELETE ON audit_log
FOR EACH ROW SIGNAL SQLSTATE '45000'
  SET MESSAGE_TEXT = 'audit_log kayitlari silinemez';

-- ------------------------------------------------------------
-- 13) PANEL YAPILACAKLARI ("Sırada sende")
--     Dönemden bağımsız, yalnız admin. Geliştirici notu YAPILACAKLAR.md
--     sunucuya yüklenmez; bu tablo panelden işaretlenen operasyonel listedir.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS checklist (
  id         CHAR(36)     NOT NULL PRIMARY KEY,
  item       VARCHAR(200) NOT NULL,
  note       VARCHAR(500) NULL,
  link       VARCHAR(40)  NULL,      -- panelde "Git" hedefi (sayfa kodu)
  sort_no    SMALLINT     NOT NULL DEFAULT 100,
  done_at    DATETIME     NULL,
  done_by    CHAR(36)     NULL,
  created_by CHAR(36)     NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

  KEY idx_checklist_sira (done_at, sort_no),
  CONSTRAINT fk_checklist_done FOREIGN KEY (done_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_checklist_created FOREIGN KEY (created_by)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- İlk kurulum maddeleri (sabit id → tekrar çalıştırmak güvenli)
INSERT IGNORE INTO checklist (id, item, note, link, sort_no) VALUES
('c0000000-0000-4000-8000-000000000001',
 'Tarayıcıdan giriş yap ve şifreyi değiştir',
 'Kurulumda verilen geçici şifre panelden değiştirilmeli.',
 'panel', 10),
('c0000000-0000-4000-8000-000000000002',
 'Gerçek veriyi gir: Bölgeler → Müşteriler → Hayvanlar → Hisse Satışı',
 'Bölge → müşteri → hayvan → hisse sırasıyla ilerle. Hisse fiyatı satış fiyatından otomatik hesaplanır.',
 'bolgeler', 20),
('c0000000-0000-4000-8000-000000000003',
 'QR etiketini telefonla tara (etiket basmadan ÖNCE şart)',
 'Panelden bir hissenin etiketini aç, QR kodunu telefon kamerasıyla oku. URL çıkmıyorsa etiket basma.',
 'hisseler', 30),
('c0000000-0000-4000-8000-000000000004',
 'saha ve muhasebe rolleriyle canlı yetki testi',
 'saha yalnız kendi bölgesini görmeli, Ödeme Takibi ve Muhasebe menüsü olmamalı. TC maskeli olmalı. muhasebe Kullanıcılar menüsünü görmemeli.',
 'kullanicilar', 40);

-- ------------------------------------------------------------
-- 14) GÜNCELLEME ZAMANI
-- ------------------------------------------------------------
DROP TRIGGER IF EXISTS trg_customers_touch;
CREATE TRIGGER trg_customers_touch BEFORE UPDATE ON customers
FOR EACH ROW SET NEW.updated_at = NOW();

-- ------------------------------------------------------------
-- 14) BAŞLANGIÇ DÖNEMİ (opsiyonel)
-- ------------------------------------------------------------
-- Aktif dönem yoksa uygulama ilk kurulumda oluşturur.
-- INSERT INTO periods (id, name, year, is_active)
-- VALUES (UUID(), '2027 Kurban Bayramı', 2027, 1);

-- ============================================================
-- NOT: RLS yok. Aşağıdaki filtreler PHP katmanında ZORUNLU:
--   saha      → customers.region_id = :kullanici_bolgesi
--   muhasebe  → payments / accounting tam; customers okuma+yazma; TC hariç
--   admin     → tam
-- Tek bir yetki sınıfı (Auth::scope()) tüm sorgularda kullanılmalı;
-- sorgu başına elle filtre yazmak unutulmaya açıktır.
-- ============================================================
