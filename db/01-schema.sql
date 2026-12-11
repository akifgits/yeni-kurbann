-- ============================================================
-- ÇATI Kurban — Veri Modeli (v1)
-- Hedef: PostgreSQL 14+ (Supabase uyumlu)
-- Tarih: 2026-12-01
--
-- TEMEL KARARLAR
--  1) Kalıcı veri (bölgeler, müşteriler, kullanıcılar) dönemden bağımsızdır.
--  2) Dönemlik veri (hayvan, hisse, ödeme, kesim, dağıtım, muhasebe) her yıl sıfırdan başlar.
--  3) TC kimlik no DÜZ METİN SAKLANMAZ: tc_enc (şifreli) + tc_hash (tekrar kontrolü) + tc_son2 (gösterim).
--     Şifre çözme anahtarı veritabanında DEĞİL, uygulama ortamındadır (env).
--  4) Teslimat durumunun TEK kaynağı shares.stage'dir. distributions yalnız kapanış kaydıdır.
--  5) QR sorgulama anonim DEĞİLDİR; dağıtım ekibi giriş yapar, yetki RLS ile denetlenir.
--  6) Her kritik işlem audit_log'a yazılır (kim, neyi, ne zaman, önce/sonra).
--
-- Bu dosya çalıştırılmadan önce gözden geçirilmelidir. Sözdizimi test edilmedi.
-- ============================================================

create extension if not exists pgcrypto;

-- ------------------------------------------------------------
-- 1) DÖNEM (yıllık kurban organizasyonu)
-- ------------------------------------------------------------
create table periods (
  id          uuid primary key default gen_random_uuid(),
  name        text        not null,
  year        int         not null check (year between 2000 and 2100),
  is_active   boolean     not null default false,
  started_at  timestamptz not null default now(),
  closed_at   timestamptz,
  created_at  timestamptz not null default now(),
  constraint periods_year_unique unique (year)
);

-- Aynı anda yalnız bir aktif dönem olabilir.
create unique index periods_single_active on periods ((true)) where is_active;

comment on column periods.is_active is 'Yalnız bir dönem aktif olabilir; kısmi indeks bunu garanti eder.';

-- ------------------------------------------------------------
-- 2) BÖLGE (kalıcı)
-- ------------------------------------------------------------
create table regions (
  id          uuid primary key default gen_random_uuid(),
  name        text        not null check (length(trim(name)) between 2 and 60),
  notes       text,
  created_at  timestamptz not null default now()
);

-- Tekrar kontrolü artık veritabanında (önceki sistemde yalnız tarayıcıdaydı).
create unique index regions_name_unique on regions (lower(trim(name)));

create table region_drivers (
  id          uuid primary key default gen_random_uuid(),
  region_id   uuid        not null references regions(id) on delete cascade,
  name        text        not null,
  phone       text,
  created_at  timestamptz not null default now()
);

create index region_drivers_region_idx on region_drivers (region_id);

-- ------------------------------------------------------------
-- 3) KULLANICI (auth.users uzantısı; Supabase kullanılırsa)
-- ------------------------------------------------------------
create table profiles (
  id             uuid primary key references auth.users(id) on delete cascade,
  email          text,
  full_name      text,
  role           text        not null default 'saha'
                             check (role in ('admin','muhasebe','saha')),
  region_id      uuid        references regions(id) on delete set null,
  allowed_menus  text[],
  is_active      boolean     not null default true,
  created_at     timestamptz not null default now(),
  -- Saha rolü mutlaka bir bölgeye bağlı olmalı.
  constraint profiles_saha_region_required
    check (role <> 'saha' or region_id is not null)
);

create index profiles_role_idx on profiles (role);

-- ------------------------------------------------------------
-- 4) MÜŞTERİ (kalıcı)
-- ------------------------------------------------------------
create table customers (
  id              uuid primary key default gen_random_uuid(),
  no              bigint generated always as identity,
  name            text        not null check (length(trim(name)) >= 2),
  phone           text,
  address         text,
  region_id       uuid        not null references regions(id) on delete restrict,
  notes           text,
  vekalet         boolean     not null default false,

  -- TC kimlik: düz metin YOK.
  tc_enc          bytea,
  tc_hash         text,
  tc_son2         text,

  -- KVKK / saklama
  kvkk_consent_at timestamptz,
  retention_until date,
  anonymized_at   timestamptz,

  created_at      timestamptz not null default now(),
  updated_at      timestamptz not null default now(),

  constraint customers_tc_exclusive check (
    (tc_enc is null and tc_hash is null and tc_son2 is null)
    or (tc_enc is not null and tc_hash is not null and tc_son2 is not null)
  )
);

-- Aynı TC iki kez girilmesin (şifre çözmeden kontrol).
create unique index customers_tc_hash_unique on customers (tc_hash) where tc_hash is not null;
create index customers_region_idx on customers (region_id);
create index customers_name_trgm_idx on customers (lower(name));

comment on column customers.retention_until is 'Bu tarihten sonra kişisel alanlar anonimleştirilir.';
comment on column customers.tc_hash is 'sha256(tc_normalize + uygulama tuzu). Anahtar DB de değil env de.';

-- ------------------------------------------------------------
-- 5) HAYVAN (dönemlik)
-- ------------------------------------------------------------
create table animals (
  id              uuid primary key default gen_random_uuid(),
  period_id       uuid        not null references periods(id) on delete cascade,
  type            text        not null check (type in ('BBAS','KBAS')),
  tag_no          text        not null check (length(trim(tag_no)) > 0),
  breed           text,
  age             text,
  live_weight     numeric(8,2) check (live_weight is null or live_weight > 0),
  buy_price       numeric(12,2) not null default 0 check (buy_price >= 0),
  sale_price      numeric(12,2) not null default 0 check (sale_price >= 0),
  share_count     int         not null default 7 check (share_count between 1 and 28),
  share_price     numeric(12,2) generated always as (
                    case when share_count > 0 then round(sale_price / share_count, 2) else 0 end
                  ) stored,
  slaughterhouse  text,
  status          text        not null default 'Bekliyor'
                              check (status in ('Bekliyor','Kesimde','Kesildi')),
  created_at      timestamptz not null default now(),

  constraint animals_tag_unique unique (period_id, tag_no),
  -- Küçükbaşta hisse bölünmesi yoktur.
  constraint animals_kbas_single_share check (type <> 'KBAS' or share_count = 1)
);

create index animals_period_idx on animals (period_id, status);

-- ------------------------------------------------------------
-- 6) HİSSE (dönemlik) — teslimat durumunun TEK kaynağı
-- ------------------------------------------------------------
create table shares (
  id              uuid primary key default gen_random_uuid(),
  animal_id       uuid        not null references animals(id) on delete cascade,
  share_no        int         not null check (share_no > 0),
  customer_id     uuid        references customers(id) on delete set null,
  price           numeric(12,2) not null default 0 check (price >= 0),
  paid_amount     numeric(12,2) not null default 0 check (paid_amount >= 0),
  payment_status  text        not null default 'Bekliyor'
                              check (payment_status in ('Bekliyor','Kismi','Odendi')),
  stage           text        not null default 'Kesimhane'
                              check (stage in ('Kesimhane','Parcalama','Paketleme',
                                               'KesimhanedenTeslim','DagitimBolgesineVerildi',
                                               'SurucuAldi','TeslimEdildi')),
  sale_date       date,
  created_at      timestamptz not null default now(),

  constraint shares_unique_per_animal unique (animal_id, share_no),
  constraint shares_paid_not_over_price check (paid_amount <= price + 0.01),
  -- Boş hissenin müşterisi de parası da olmaz.
  constraint shares_empty_share_clean check (
    customer_id is not null or (price = 0 and paid_amount = 0)
  )
);

create index shares_customer_idx on shares (customer_id);
create index shares_stage_idx on shares (stage);

-- ------------------------------------------------------------
-- 7) ÖDEME (dönemlik)
-- ------------------------------------------------------------
create table payments (
  id              uuid primary key default gen_random_uuid(),
  period_id       uuid        not null references periods(id) on delete cascade,
  customer_id     uuid        not null references customers(id) on delete restrict,
  share_id        uuid        references shares(id) on delete set null,
  paid_at         timestamptz not null default now(),
  amount          numeric(12,2) not null check (amount > 0),
  method          text        not null
                              check (method in ('Nakit','Havale','EFT','KrediKarti','Diger')),
  description     text,
  collected_by    uuid        references profiles(id) on delete set null,
  receipt_no      text,
  created_at      timestamptz not null default now()
);

create index payments_customer_idx on payments (customer_id, paid_at desc);
create index payments_period_idx on payments (period_id, paid_at desc);
create unique index payments_receipt_unique on payments (receipt_no) where receipt_no is not null;

-- ------------------------------------------------------------
-- 8) KESİM PLANI (dönemlik)
-- ------------------------------------------------------------
create table slaughter_plans (
  id              uuid primary key default gen_random_uuid(),
  period_id       uuid        not null references periods(id) on delete cascade,
  planned_date    date        not null,
  planned_time    time,
  slaughterhouse  text        not null,
  staff           text,
  status          text        not null default 'Planlandi'
                              check (status in ('Planlandi','Tamamlandi','Iptal')),
  completed_at    timestamptz,
  created_at      timestamptz not null default now()
);

create index slaughter_plans_period_idx on slaughter_plans (period_id, planned_date);

create table slaughter_plan_animals (
  plan_id         uuid not null references slaughter_plans(id) on delete cascade,
  animal_id       uuid not null references animals(id) on delete cascade,
  primary key (plan_id, animal_id)
);

-- ------------------------------------------------------------
-- 9) DAĞITIM KAPANIŞ KAYDI (dönemlik)
--    Durum taşımaz; yalnız "kim, ne zaman, nasıl teslim aldı" bilgisi.
-- ------------------------------------------------------------
create table distributions (
  share_id        uuid primary key references shares(id) on delete cascade,
  recipient       text        not null check (length(trim(recipient)) > 0),
  delivered_at    timestamptz not null default now(),
  method          text        not null default 'Elden'
                              check (method in ('Elden','Kargo','Surucu','Diger')),
  delivered_by    uuid        references profiles(id) on delete set null,
  note            text
);

-- ------------------------------------------------------------
-- 10) MUHASEBE (dönemlik)
-- ------------------------------------------------------------
create table accounting (
  id              uuid primary key default gen_random_uuid(),
  period_id       uuid        not null references periods(id) on delete cascade,
  type            text        not null check (type in ('gelir','gider')),
  category        text        not null,
  amount          numeric(12,2) not null check (amount > 0),
  entry_date      date        not null default current_date,
  description     text,
  source          text        not null default 'manuel'
                              check (source in ('manuel','hisse_tahsilat','hayvan_alim')),
  source_id       uuid,
  created_by      uuid        references profiles(id) on delete set null,
  created_at      timestamptz not null default now()
);

create index accounting_period_idx on accounting (period_id, entry_date desc);

-- ------------------------------------------------------------
-- 11) DENETİM İZİ (kim neyi yaptı)
-- ------------------------------------------------------------
create table audit_log (
  id          bigint generated always as identity primary key,
  at          timestamptz not null default now(),
  actor_id    uuid        references profiles(id) on delete set null,
  actor_email text,
  action      text        not null,          -- ör. 'tc_goruntule', 'musteri_sil', 'hisse_satis'
  entity      text        not null,          -- ör. 'customers', 'shares'
  entity_id   text,
  before      jsonb,
  after       jsonb,
  ip          inet,
  note        text
);

create index audit_log_at_idx on audit_log (at desc);
create index audit_log_entity_idx on audit_log (entity, entity_id);
create index audit_log_action_idx on audit_log (action, at desc);

comment on table audit_log is 'TC görüntüleme dahil tüm hassas işlemler buraya yazılır; silinemez (trigger ile korunur).';

-- ============================================================
-- ROW LEVEL SECURITY
-- (Supabase kullanılıyorsa; kendi API katmanı kullanılırsa da savunma katmanı olarak kalır)
-- ============================================================

alter table periods                 enable row level security;
alter table regions                 enable row level security;
alter table region_drivers          enable row level security;
alter table profiles                enable row level security;
alter table customers               enable row level security;
alter table animals                 enable row level security;
alter table shares                  enable row level security;
alter table payments                enable row level security;
alter table slaughter_plans         enable row level security;
alter table slaughter_plan_animals  enable row level security;
alter table distributions           enable row level security;
alter table accounting              enable row level security;
alter table audit_log               enable row level security;

create or replace function current_role_name() returns text as $$
  select role from profiles where id = auth.uid() and is_active;
$$ language sql stable security definer set search_path = public;

create or replace function current_region_id() returns uuid as $$
  select region_id from profiles where id = auth.uid() and is_active;
$$ language sql stable security definer set search_path = public;

create or replace function is_admin() returns boolean as $$
  select current_role_name() = 'admin';
$$ language sql stable security definer set search_path = public;

create or replace function is_finance() returns boolean as $$
  select current_role_name() in ('admin','muhasebe');
$$ language sql stable security definer set search_path = public;

-- --- profiles ---
create policy profiles_self_read   on profiles for select using (id = auth.uid() or is_admin());
create policy profiles_admin_write on profiles for all    using (is_admin()) with check (is_admin());

-- --- periods ---
create policy periods_read  on periods for select using (auth.uid() is not null);
create policy periods_admin on periods for all    using (is_admin()) with check (is_admin());

-- --- regions / drivers ---
create policy regions_read on regions for select using (auth.uid() is not null);
create policy regions_admin on regions for all using (is_admin()) with check (is_admin());

create policy drivers_read on region_drivers for select using (auth.uid() is not null);
create policy drivers_admin on region_drivers for all using (is_admin()) with check (is_admin());
create policy drivers_saha on region_drivers for all
  using (current_role_name() = 'saha' and region_id = current_region_id())
  with check (current_role_name() = 'saha' and region_id = current_region_id());

-- --- customers: saha yalnız kendi bölgesi, muhasebe okur, admin tam ---
create policy customers_read on customers for select using (
  is_admin() or current_role_name() = 'muhasebe'
  or (current_role_name() = 'saha' and region_id = current_region_id())
);
create policy customers_admin_write on customers for all using (is_admin()) with check (is_admin());
create policy customers_muhasebe_write on customers for update
  using (current_role_name() = 'muhasebe') with check (current_role_name() = 'muhasebe');
create policy customers_saha_write on customers for update
  using (current_role_name() = 'saha' and region_id = current_region_id())
  with check (current_role_name() = 'saha' and region_id = current_region_id());

-- --- animals: herkes okur, admin yazar, saha hisse satabilir ---
create policy animals_read  on animals for select using (auth.uid() is not null);
create policy animals_admin on animals for all using (is_admin()) with check (is_admin());

-- --- shares: saha kendi bölgesinin müşterilerine satış yapar ---
create policy shares_read on shares for select using (
  is_finance() or exists (
    select 1 from customers c where c.id = shares.customer_id and c.region_id = current_region_id()
  )
);
create policy shares_admin on shares for all using (is_admin()) with check (is_admin());
create policy shares_finance_update on shares for update
  using (current_role_name() = 'muhasebe') with check (current_role_name() = 'muhasebe');
create policy shares_saha on shares for all
  using (current_role_name() = 'saha' and exists (
    select 1 from customers c where c.id = shares.customer_id and c.region_id = current_region_id()
  ))
  with check (current_role_name() = 'saha' and exists (
    select 1 from customers c where c.id = shares.customer_id and c.region_id = current_region_id()
  ));

-- --- payments / accounting: yalnız admin + muhasebe ---
create policy payments_finance on payments for all using (is_finance()) with check (is_finance());
create policy accounting_finance on accounting for all using (is_finance()) with check (is_finance());

-- --- kesim ---
create policy plans_read  on slaughter_plans for select using (auth.uid() is not null);
create policy plans_admin on slaughter_plans for all using (is_admin()) with check (is_admin());
create policy plan_animals_read  on slaughter_plan_animals for select using (auth.uid() is not null);
create policy plan_animals_admin on slaughter_plan_animals for all using (is_admin()) with check (is_admin());

-- --- dağıtım: dağıtım ekibi (saha) aşama + teslim yapabilir ---
create policy distributions_read on distributions for select using (auth.uid() is not null);
create policy distributions_admin on distributions for all using (is_admin()) with check (is_admin());
create policy distributions_saha on distributions for insert with check (
  current_role_name() = 'saha' and exists (
    select 1 from shares s
      join customers c on c.id = s.customer_id
     where s.id = distributions.share_id and c.region_id = current_region_id()
  )
);

-- --- denetim izi: yalnız admin okur, kimse silemez ---
create policy audit_read on audit_log for select using (is_admin());

-- ============================================================
-- DENETİM İZİ SİLİNEMEZ
-- ============================================================
create or replace function audit_log_immutable() returns trigger as $$
begin
  raise exception 'audit_log kayıtları silinemez veya değiştirilemez';
end;
$$ language plpgsql;

create trigger audit_log_no_update before update on audit_log
  for each row execute function audit_log_immutable();
create trigger audit_log_no_delete before delete on audit_log
  for each row execute function audit_log_immutable();

-- ============================================================
-- GÜNCELLEME ZAMANI
-- ============================================================
create or replace function touch_updated_at() returns trigger as $$
begin
  new.updated_at := now();
  return new;
end;
$$ language plpgsql;

create trigger customers_touch before update on customers
  for each row execute function touch_updated_at();
