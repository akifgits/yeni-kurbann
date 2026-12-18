#!/usr/bin/env node
'use strict';

/**
 * 2023 Gökmeydan aktarımında eklenen müşterilerin telefonlarını normalize eder.
 * Kural: rakamlar → baştaki 90 kaldır → baştaki 0'lar kaldır → 10 hane ise yaz,
 * değilse dokunma ve say.
 *
 * Kullanım:
 *   node tools/telefon-normalize.js [--prova]
 *
 * Giriş bilgisi:
 *   Yönetici e-postası: akif@anadolu.edu.tr
 *   Şifre: isler\gizli\PROFREHOST.md satır 216 (asla yazdırılmaz).
 *
 * Kurallar:
 *  - Yalnız notes alanı "2023 Gökmeydan listesi" ile başlayan kayıtlara dokunulur.
 *  - PUT gövdesinde mevcut alanlar aynen gönderilir; yalnız phone değişir.
 *  - İstekler arası ~1 sn; 429'da beklenir.
 *  - 401'de hemen durulur; ard arda 3 hatadan sonra durulur.
 *  - Kişisel veri yazdırılmaz; yalnız sayılar.
 */

const fs = require('fs');
const path = require('path');

const KOK = path.join(__dirname, '..');
const LIVE_CLIENT_YOL = path.join(KOK, '..', 'kurban', 'cati-on', 'scripts', 'lib', 'live-client.js');
const PROFREHOST_YOL = path.join(KOK, '..', 'gizli', 'PROFREHOST.md');
const SIFRE_SATIRI = 216; // 1 tabanlı
const BASE = (process.env.CK_BASE || 'https://ckurban.liveblog365.com').replace(/\/+$/, '');
const EPOSTA = process.env.CK_LIVE_EMAIL || 'akif@anadolu.edu.tr';

const NOT_ONEKI = '2023 Gökmeydan listesi';
const ISTEK_ARASI_MS = 1000;
const BEKLE_429_MS = 15000;
const MAX_429 = 3;
const ARDISIK_HATA_SINIRI = 3;

// ---------------- yardımcılar ----------------

function uyu(ms) {
  return new Promise((cozum) => setTimeout(cozum, ms));
}

/** PROFREHOST.md satır 216'daki şifre. Değer asla yazdırılmaz. */
function sifreOku() {
  const satirlar = fs.readFileSync(PROFREHOST_YOL, 'utf8').split(/\r?\n/);
  const satir = satirlar[SIFRE_SATIRI - 1] || '';
  const ikiNokta = satir.indexOf(':');
  const sifre = (ikiNokta >= 0 ? satir.slice(ikiNokta + 1) : satir).trim();
  if (sifre === '') throw new Error('Şifre satırı boş; durduruldu.');
  return sifre;
}

/** Telefon kuralı: 90 → 0'lar → 10 hane. Uymuyorsa null. */
function telefonNormalize(ham) {
  let d = String(ham ?? '').replace(/\D+/g, '');
  if (d.startsWith('90')) d = d.slice(2);
  d = d.replace(/^0+/, '');
  return d.length === 10 ? d : null;
}

function rakamlar(v) {
  return String(v ?? '').replace(/\D+/g, '');
}

/** 11 hane ve 0 ile başlıyor mu? (doğrulama ölçütü) */
function onBirHaneSifirli(telefon) {
  const d = rakamlar(telefon);
  return d.length === 11 && d.startsWith('0');
}

/**
 * HTTP istemcisi: çerez duvarı (bot) + Bearer bilet + 1 sn aralık +
 * 429 için sınırlı tekrar. Ağ hatasında en fazla 2 tekrar.
 */
function httpIstemcisi(bot, tokenAl, ua) {
  let sonIstek = 0;

  async function bekleSira() {
    const fark = Date.now() - sonIstek;
    if (fark < ISTEK_ARASI_MS) await uyu(ISTEK_ARASI_MS - fark);
    sonIstek = Date.now();
  }

  async function istek(yontem, yol, govde) {
    let deneme429 = 0;
    let denemeAg = 0;
    for (;;) {
      await bekleSira();
      const basliklar = { 'User-Agent': ua };
      if (bot) basliklar.Cookie = bot;
      const token = tokenAl();
      if (token) basliklar.Authorization = 'Bearer ' + token;
      const init = { method: yontem, headers: basliklar, signal: AbortSignal.timeout(30000) };
      if (govde !== undefined) {
        basliklar['Content-Type'] = 'application/json; charset=utf-8';
        init.body = JSON.stringify(govde);
      }
      let yanit;
      try {
        yanit = await fetch(BASE + yol, init);
      } catch (e) {
        if (denemeAg < 2) {
          denemeAg++;
          await uyu(2000);
          continue;
        }
        throw new Error('ağ hatası (' + (e && e.name ? e.name : 'bilinmeyen') + ')');
      }
      const metin = await yanit.text();
      let json = null;
      try { json = JSON.parse(metin); } catch (e) { /* JSON değil (ör. çerez duvarı) */ }
      if (yanit.status === 429) {
        if (deneme429 >= MAX_429) return { durum: 429, json, metin };
        deneme429++;
        const ra = Number(yanit.headers.get('retry-after'));
        await uyu(Number.isFinite(ra) && ra > 0 ? ra * 1000 : BEKLE_429_MS);
        continue;
      }
      return { durum: yanit.status, json, metin };
    }
  }

  return { istek };
}

/** Giriş: tek deneme. 401'de asla tekrar denenmez (hesap kilidi riski). */
async function girisYap(istek) {
  const r = await istek('POST', '/api/giris', { email: EPOSTA, password: sifreOku() });
  if (r.durum === 401) {
    throw new Error('Giriş 401 döndü; tekrar denenmeyecek (hesap kilidi riski).');
  }
  if (r.durum !== 200 || !r.json || !r.json.token) {
    throw new Error('Giriş başarısız: HTTP ' + r.durum);
  }
  return String(r.json.token);
}

/** Birincil yol 404 ise yedek yolu dener. */
async function yolSec(istek, birincil, yedek) {
  const r = await istek('GET', birincil);
  if (r.durum !== 404) return { yol: birincil, ilk: r };
  const r2 = await istek('GET', yedek);
  if (r2.durum !== 404) return { yol: yedek, ilk: r2 };
  return { yol: birincil, ilk: r };
}

/** Tüm müşterileri sayfa sayfa çeker. */
async function musterileriGetir(istek, tabanYol) {
  const hepsi = [];
  let sayfa = 1;
  for (;;) {
    const r = await istek('GET', tabanYol + '?arsiv=1&sayfa=' + sayfa + '&boy=200');
    if (r.durum !== 200 || !r.json || !Array.isArray(r.json.items)) {
      throw new Error('Müşteri listesi alınamadı: HTTP ' + r.durum);
    }
    hepsi.push(...r.json.items);
    const sayfaSayisi = Number(r.json.meta && r.json.meta.sayfaSayisi ? r.json.meta.sayfaSayisi : 0);
    if (r.json.items.length === 0 || sayfa >= sayfaSayisi) break;
    sayfa++;
    if (sayfa > 500) throw new Error('Sayfalama sınırı aşıldı.');
  }
  return hepsi;
}

/** PUT gövdesi: mevcut alanlar aynen, yalnız phone yeni değer. */
function guncellemeGovdesi(m, yeniTelefon) {
  const govde = {
    name: m.name,
    phone: yeniTelefon,
    address: m.address ?? null,
    region_id: m.region_id,
    notes: m.notes ?? null,
    vekalet: m.vekalet === true || m.vekalet === 1,
    ticari_ileti_izni: m.ticari_ileti_izni === true || m.ticari_ileti_izni === 1,
  };
  return govde;
}

/** 422 gövdesinden yalnız alan adlarını özetler (değer yazdırmaz). */
function alanOzeti(json) {
  if (json && json.fields && typeof json.fields === 'object') {
    return Object.keys(json.fields).join(', ');
  }
  return 'gövde';
}

// ---------------- ana akış ----------------

async function main() {
  const prova = process.argv.includes('--prova');
  const baslangic = Date.now();

  if (!fs.existsSync(PROFREHOST_YOL)) {
    console.error('Giriş dosyası bulunamadı; durduruldu.');
    process.exitCode = 2;
    return;
  }
  const { createClient, UA } = require(LIVE_CLIENT_YOL);

  console.log((prova ? '[PROVA] ' : '[CANLI] ') + 'Çerez duvarı çözülüyor...');
  const bot = (await createClient(BASE)).bot;
  let token = '';
  const { istek } = httpIstemcisi(bot, () => token, UA);

  token = await girisYap(istek);
  console.log('Giriş: OK (HTTP 200)');

  const musteriSecim = await yolSec(istek, '/api/musteriler', '/api/customers');
  const MUSTERI_YOL = musteriSecim.yol;
  if (musteriSecim.ilk.durum !== 200) {
    throw new Error('Müşteri ucu bulunamadı: HTTP ' + musteriSecim.ilk.durum);
  }

  // ---- 1) Küme: notes "2023 Gökmeydan listesi" ile başlayanlar ----
  const onceki = await musterileriGetir(istek, MUSTERI_YOL);
  const kume = onceki.filter((m) => String(m.notes ?? '').startsWith(NOT_ONEKI));

  let telefonlu = 0;
  let guncellenecek = 0;
  let zatenDuzenli = 0;
  let telefonuYok = 0;
  let dokunulmayan = 0;
  const plan = [];

  for (const m of kume) {
    const mevcut = m.phone ?? null;
    if (mevcut === null || String(mevcut).trim() === '') { telefonuYok++; continue; }
    telefonlu++;
    const yeni = telefonNormalize(mevcut);
    if (yeni === null) { dokunulmayan++; continue; }
    if (rakamlar(mevcut) === yeni) { zatenDuzenli++; continue; }
    plan.push({ m, yeni });
    guncellenecek++;
  }

  console.log('Küme (not öneki)      : ' + kume.length);
  console.log('Telefonu olan         : ' + telefonlu);
  if (prova) {
    console.log('Güncellenecek         : ' + guncellenecek);
    console.log('Değişmeyecek (zaten)  : ' + zatenDuzenli);
    console.log('Telefonu yok          : ' + telefonuYok);
    console.log('Dokunulmayan (10 hane değil): ' + dokunulmayan);
    console.log('PROVA: yazma yok.');
    return;
  }

  // ---- 2) Güncelle ----
  let guncellenen = 0;
  let hata = 0;
  let ardisikHata = 0;
  let durdu = false;
  const hataOzetleri = [];

  for (let i = 0; i < plan.length; i++) {
    const { m, yeni } = plan[i];
    const r = await istek('PUT', MUSTERI_YOL + '/' + encodeURIComponent(String(m.id)), guncellemeGovdesi(m, yeni));

    if (r.durum === 401) throw new Error('Oturum düştü (401); durduruldu.');

    if (r.durum === 200 || r.durum === 204) {
      guncellenen++;
      ardisikHata = 0;
    } else {
      hata++;
      ardisikHata++;
      hataOzetleri.push('HTTP ' + r.durum + (r.durum === 422 ? ' (' + alanOzeti(r.json) + ')' : ''));
      if (ardisikHata >= ARDISIK_HATA_SINIRI) {
        console.error('Ard arda ' + ARDISIK_HATA_SINIRI + ' hata; durduruldu.');
        durdu = true;
        break;
      }
    }

    if ((i + 1) % 10 === 0 || i + 1 === plan.length) {
      console.log('İşlenen: ' + (i + 1) + '/' + plan.length + ' · güncellenen ' + guncellenen + ' · hata ' + hata);
    }
  }

  // ---- 3) Doğrulama: tekrar çek ----
  const sonraki = await musterileriGetir(istek, MUSTERI_YOL);
  const sonKume = sonraki.filter((m) => String(m.notes ?? '').startsWith(NOT_ONEKI));
  const kalanSifirli = sonKume.filter((m) => onBirHaneSifirli(m.phone)).length;
  const kalanTelefonlu = sonKume.filter((m) => m.phone !== null && String(m.phone).trim() !== '').length;

  const sure = Math.round((Date.now() - baslangic) / 1000);
  console.log('');
  console.log('=== Gökmeydan telefon normalizasyonu (CANLI) ===');
  console.log('Küme (not öneki)      : ' + kume.length);
  console.log('Telefonu olan         : ' + telefonlu);
  console.log('Güncellenen           : ' + guncellenen);
  console.log('Değişmeyen (zaten)    : ' + zatenDuzenli);
  console.log('Telefonu yok          : ' + telefonuYok);
  console.log('Dokunulmayan (10 hane değil): ' + dokunulmayan);
  console.log('Hata                  : ' + hata);
  for (const h of hataOzetleri) console.log('  - ' + h);
  console.log('Doğrulama             : küme ' + sonKume.length + ' · telefonlu ' + kalanTelefonlu +
    ' · 11 haneli 0 ile başlayan kalan ' + kalanSifirli);
  console.log('Süre                  : ' + sure + ' sn');

  if (durdu || hata > 0 || kalanSifirli > 0) process.exitCode = 1;
}

main().catch((e) => {
  console.error('DURDURULDU: ' + (e && e.message ? e.message : e));
  process.exitCode = 1;
});
