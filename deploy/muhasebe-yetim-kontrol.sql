-- SALT OKUNUR kontrol: muhasebe ayna kayitlarinda yetim var mi?
-- Alici: canli phpMyAdmin'de calistirilir; bu dosyada yazma iclemi YOKTUR.

-- 1) Hisse tahsilat yetimleri: ozet (kaynak odemesi olmayan accounting satirlari)
SELECT COUNT(*) AS yetim_sayisi,
       COALESCE(SUM(a.amount), 0) AS yetim_tutar
  FROM accounting a
  LEFT JOIN payments p ON p.id = a.source_id
 WHERE a.source = 'hisse_tahsilat'
   AND p.id IS NULL;

-- 1b) Hisse tahsilat yetimleri: ornek kayitlar (ilk 20)
SELECT a.id AS accounting_id,
       a.source_id AS olmayan_odeme_id,
       a.amount,
       a.category,
       a.entry_date,
       a.period_id,
       a.description,
       a.created_at
  FROM accounting a
  LEFT JOIN payments p ON p.id = a.source_id
 WHERE a.source = 'hisse_tahsilat'
   AND p.id IS NULL
 ORDER BY a.created_at DESC
 LIMIT 20;

-- 2) Hayvan alim yetimleri: ozet (kaynak hayvani olmayan accounting satirlari)
SELECT COUNT(*) AS yetim_sayisi,
       COALESCE(SUM(a.amount), 0) AS yetim_tutar
  FROM accounting a
  LEFT JOIN animals an ON an.id = a.source_id
 WHERE a.source = 'hayvan_alim'
   AND an.id IS NULL;

-- 2b) Hayvan alim yetimleri: ornek kayitlar (ilk 20)
SELECT a.id AS accounting_id,
       a.source_id AS olmayan_hayvan_id,
       a.amount,
       a.category,
       a.entry_date,
       a.period_id,
       a.description,
       a.created_at
  FROM accounting a
  LEFT JOIN animals an ON an.id = a.source_id
 WHERE a.source = 'hayvan_alim'
   AND an.id IS NULL
 ORDER BY a.created_at DESC
 LIMIT 20;

-- 3) Ters yonde kontrol: muhasebe aynasi olmayan odemeler (bilgi amacli ozet)
SELECT COUNT(*) AS aynasiz_odeme_sayisi,
       COALESCE(SUM(p.amount), 0) AS aynasiz_tutar
  FROM payments p
  LEFT JOIN accounting a
         ON a.source = 'hisse_tahsilat' AND a.source_id = p.id
 WHERE a.id IS NULL;
