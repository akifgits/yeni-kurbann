#!/usr/bin/env node
'use strict';

/**
 * Gökmeydan 2023 müşteri listesini (Markdown tablo) ÇATI Kurban CANLI
 * API'sine aktarır. Yerel prova betiği tools/musteri-aktar.php ile aynı
 * normalleştirme/tekilleştirme kurallarını uygular.
 *
 * Kullanım:
 *   CK_LIVE_PASSWORD=... node tools/canli-musteri-aktar.js [--prova]
 *
 * Ortam değişkenleri:
 *   CK_LIVE_PASSWORD  (zorunlu) yönetici şifresi; asla yazdırılmaz
 *   CK_LIVE_EMAIL     varsayılan: akif@anadolu.edu.tr
 *   CK_BASE           varsayılan: https://ckurban.liveblog365.com
 *   CK_MD             varsayılan: yedek/gokmeydan-2023.md
 *   CK_LIVE_CLIENT    varsayılan: ../kurban/cati-on/scripts/lib/live-client.js
 *
 * Kurallar:
 *  - Telefon: yalnız rakam; 10 hane → başa 0; 90 ile başlayan 12 hane → 0 + kalan.
 *  - Tel1 boşsa Tel2 kullanılır.
 *  - Bölge: büyük/küçük harf duyarsız; Odunpazarı / Tepebaşı / Küçükbaş.
 *  - Dosya içi tekilleştirme: isim + telefon.
 *  - Canlıda tekilleştirme: isim + telefon + bölge.
 *  - İstekler arası ~1 sn; 429'da bekle ve en fazla 3 kez tekrar dene.
 *  - Ard arda 3 beklenmeyen hatada durur.
 *  - Kişisel veri yazdırılmaz; yalnız sayılar, bölge adları ve alan adları.
 */

const fs = require('fs');
const path = require('path');

const KOK = path.join(__dirname, '..');
const MD_YOL = process.env.CK_MD || path.join(KOK, 'yedek', 'gokmeydan-2023.md');
const LIVE_CLIENT_YOL = process.env.CK_LIVE_CLIENT ||
  path.join(KOK, '..', 'kurban', 'cati-on', 'scripts', 'lib', 'live-client.js');
const BASE = (process.env.CK_BASE || 'https://ckurban.liveblog365.com').replace(/\/+$/, '');
const EPOSTA = process.env.CK_LIVE_EMAIL || 'akif@anadolu.edu.tr';
const SIFRE = process.env.CK_LIVE_PASSWORD || '';

const ISTEK_ARASI_MS = 1000;   // istekler arası en az 1 sn (dakikada 120 sınırı)
const BEKLE_429_MS = 15000;    // 429 gelince bekleme
const MAX_429 = 3;            // 429 için en fazla tekrar
const ARDISIK_HATA_SINIRI = 3; // beklenmeyen hata sınırı

// Görünen bölge adları; anahtar trKey (Türkçe küçük harf) ile.
const BOLGE_ADLARI = new Map([
  ['odunpazarı', 'Odunpazarı'],
  ['tepebaşı', 'Tepebaşı'],
  ['küçükbaş', 'Küçükbaş'],
]);

// ---------------- yardımcılar ----------------

function uyu(ms) {
  return new Promise((cozum) => setTimeout(cozum, ms));
}

/** Kod noktası uzunluğu (PHP mb_strlen karşılığı). */
function uzunluk(s) {
  return [...String(s)].length;
}

/** Türkçe küçük harf: İ→i, I→ı, sonra normal küçültme. */
function trLower(s) {
  return String(s).replace(/İ/g, 'i').replace(/I/g, 'ı').toLowerCase();
}

/** Karşılaştırma anahtarı: kırp + iç boşluk sadeleştir + Türkçe küçük harf. */
function trKey(s) {
  return trLower(String(s).trim().replace(/\s+/gu, ' '));
}

/** Telefon kuralı: yalnız rakam; 10 hane → 0 önek; 90+10 hane → 0 + kalan. */
function telefonDuzelt(ham) {
  const d = String(ham ?? '').replace(/\D+/g, '');
  if (d === '') return null;
  if (d.length === 12 && d.startsWith('90')) return '0' + d.slice(2);
  if (d.length === 10) return '0' + d;
  return d; // eksik/uzun: ham rakamlar korunur
}

function rakamlar(v) {
  return String(v ?? '').replace(/\D+/g, '');
}

/** API telefon kuralı (V::telefon): boş ya da 10-13 rakam. */
function telefonApiGecerli(telefon) {
  return telefon === null || (telefon.length >= 10 && telefon.length <= 13);
}

/**
 * Bir kaydın canlıda aranacak anahtarları. Telefon API kuralına uymuyorsa
 * (10-13 hane dışı) müşteri telefonsuz kaydedilmiş olabilir; o anahtar da
 * aranır ki ikinci koşum çift kayıt üretmesin.
 */
function aramaAnahtarlari(ad, telefon, bolgeId) {
  const anahtarlar = [musteriAnahtari(ad, telefon, bolgeId)];
  if (telefon !== null && !telefonApiGecerli(telefon)) {
    anahtarlar.push(musteriAnahtari(ad, null, bolgeId));
  }
  return anahtarlar;
}

/** Canlı tekilleştirme anahtarı: isim + telefon + bölge. */
function musteriAnahtari(ad, telefon, bolgeId) {
  return trKey(ad) + '|' + rakamlar(telefon) + '|' + String(bolgeId ?? '');
}

/** Markdown tablosunun veri satırlarını hücre dizileri olarak döndürür. */
function mdVeriSatirlari(icerik) {
  const satirlar = [];
  for (const ham of String(icerik).split(/\r\n|\r|\n/)) {
    const s = ham.trim();
    if (s === '' || !s.startsWith('|')) continue;
    if (/^\|[\s:\-|]+\|$/.test(s)) continue; // ayırıcı satır
    const parca = s.split('|');
    if (parca.length > 0 && parca[0].trim() === '') parca.shift();
    if (parca.length > 0 && parca[parca.length - 1].trim() === '') parca.pop();
    const hucre = parca.map((c) => c.trim());
    if (hucre.length > 0 && trKey(hucre[0]) === 'kesimhane') continue; // başlık
    satirlar.push(hucre);
  }
  return satirlar;
}

/**
 * HTTP istemcisi: çerez duvarı çerezi (bot) + Bearer bilet + 1 sn aralık +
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
  const r = await istek('POST', '/api/giris', { email: EPOSTA, password: SIFRE });
  if (r.durum === 401) {
    throw new Error('Giriş 401 döndü; tekrar denenmeyecek (hesap kilidi riski).');
  }
  if (r.durum !== 200 || !r.json || !r.json.token) {
    throw new Error('Giriş başarısız: HTTP ' + r.durum);
  }
  return String(r.json.token);
}

/** Birincil yol 404 ise yedek yolu dener (canlı sürüm adlandırması farklı olabilir). */
async function yolSec(istek, birincil, yedek) {
  const r = await istek('GET', birincil);
  if (r.durum !== 404) return { yol: birincil, ilk: r };
  const r2 = await istek('GET', yedek);
  if (r2.durum !== 404) return { yol: yedek, ilk: r2 };
  return { yol: birincil, ilk: r };
}

async function bolgeListesi(istek, yol, ilkYanit) {
  const r = ilkYanit || (await istek('GET', yol));
  if (r.durum !== 200 || !r.json || !Array.isArray(r.json.items)) {
    throw new Error('Bölge listesi alınamadı: HTTP ' + r.durum);
  }
  return r.json.items;
}

/** Tüm müşterileri sayfa sayfa çeker (arşivliler dahil). */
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

/** 422 gövdesinde telefon alanı mı suçlanıyor? */
function telefonHatasi(json) {
  if (!json) return false;
  if (json.fields && Object.prototype.hasOwnProperty.call(json.fields, 'phone')) return true;
  return typeof json.error === 'string' && /telefon/i.test(json.error);
}

/** 422 gövdesinden yalnız alan adlarını özetler (değer yazdırmaz). */
function alanOzeti(json) {
  if (json && json.fields && typeof json.fields === 'object') {
    return Object.keys(json.fields).join(', ');
  }
  return 'gövde';
}

function anahtarSeti(musteriler) {
  const set = new Set();
  for (const m of musteriler) set.add(musteriAnahtari(m.name, m.phone, m.region_id));
  return set;
}

// ---------------- ana akış ----------------

async function main() {
  const prova = process.argv.includes('--prova');
  const baslangic = Date.now();

  if (!SIFRE) {
    console.error('CK_LIVE_PASSWORD ortam değişkeni gerekli; durduruldu.');
    process.exitCode = 2;
    return;
  }
  if (!fs.existsSync(MD_YOL)) {
    console.error('Veri dosyası bulunamadı: ' + MD_YOL);
    process.exitCode = 2;
    return;
  }
  const { createClient, UA } = require(LIVE_CLIENT_YOL);

  // ---- 1) Veri dosyasını ayrıştır, normalleştir, dosya içinde tekilleştir ----
  const icerik = fs.readFileSync(MD_YOL, 'utf8');
  const satirlar = mdVeriSatirlari(icerik);

  const kayitlar = [];
  const gorulen = new Set();
  const hatalar = new Map();
  let okunan = 0;
  let tekil = 0;
  let dosyaIcindeYinelenen = 0;
  let hatali = 0;
  let apiTelefonKuraliDisi = 0;

  function hataEkle(neden) {
    hatalar.set(neden, (hatalar.get(neden) || 0) + 1);
    hatali++;
  }

  for (let i = 0; i < satirlar.length; i++) {
    const h = satirlar[i].slice();
    while (h.length < 7) h.push('');
    const satirNo = i + 1; // veri satırı sırası (kimliksiz)
    okunan++;

    const ad = h[2].trim().replace(/\s+/gu, ' ');
    if (ad === '') { hataEkle('boş isim'); continue; }
    if (uzunluk(ad) < 2 || uzunluk(ad) > 120) { hataEkle('isim uzunluğu geçersiz'); continue; }

    const bolgeAnahtar = trKey(h[0]);
    if (!BOLGE_ADLARI.has(bolgeAnahtar)) { hataEkle('bilinmeyen bölge adı'); continue; }
    const bolgeAd = BOLGE_ADLARI.get(bolgeAnahtar);

    const telefon = telefonDuzelt(h[4] !== '' ? h[4] : h[5]);
    if (telefon !== null && telefon.length > 24) { hataEkle('telefon çok uzun'); continue; }
    // API kuralı (V::telefon): rakam uzunluğu 10-13. Dışındaysa aktarımda
    // telefonsuz denenecek; sayaç raporda görünür.
    if (telefon !== null && (telefon.length < 10 || telefon.length > 13)) apiTelefonKuraliDisi++;

    // Dosya içi tekilleştirme: aynı isim + aynı telefon
    const anahtar = trKey(ad) + '|' + (telefon ?? '');
    if (gorulen.has(anahtar)) { dosyaIcindeYinelenen++; continue; }
    gorulen.add(anahtar);
    tekil++;

    const adres = h[3].trim();
    if (uzunluk(adres) > 2000) { hataEkle('adres çok uzun'); continue; }

    const kesimSirasi = h[1].trim();
    const teslimat = h[6].trim() !== '' ? h[6].trim() : 'Gökmeydan';
    const not = '2023 Gökmeydan listesi · kesim sırası ' +
      (kesimSirasi !== '' ? kesimSirasi : '?') + ' · teslimat ' + teslimat;
    if (uzunluk(not) > 2000) { hataEkle('not çok uzun'); continue; }

    kayitlar.push({ satirNo, ad, telefon, bolgeAd, adres, not });
  }

  // ---- 2) Canlıya bağlan ----
  console.log((prova ? '[PROVA] ' : '[CANLI] ') + 'Çerez duvarı çözülüyor...');
  const bot = (await createClient(BASE)).bot;
  let token = '';
  const { istek } = httpIstemcisi(bot, () => token, UA);

  token = await girisYap(istek);
  console.log('Giriş: OK (HTTP 200)');

  // ---- 3) Yolları seç (canlı adlandırma farklıysa yedeğe düş) ----
  const bolgeSecim = await yolSec(istek, '/api/bolgeler', '/api/regions');
  const BOLGE_YOL = bolgeSecim.yol;
  const musteriSecim = await yolSec(istek, '/api/musteriler', '/api/customers');
  const MUSTERI_YOL = musteriSecim.yol;

  // ---- 4) Bölgeler: mevcutları eşleştir, eksikleri oluştur ----
  const bolgeItems = await bolgeListesi(istek, BOLGE_YOL, bolgeSecim.ilk);
  const bolgeHarita = new Map(); // trKey -> {id, name}
  for (const b of bolgeItems) {
    const k = trKey(String(b.name));
    if (!bolgeHarita.has(k)) bolgeHarita.set(k, { id: String(b.id), name: String(b.name) });
  }

  const kullanilanBolgeler = [];
  for (const k of kayitlar) if (!kullanilanBolgeler.includes(k.bolgeAd)) kullanilanBolgeler.push(k.bolgeAd);

  let yeniBolge = 0;
  for (const bolgeAd of kullanilanBolgeler) {
    const anahtar = trKey(bolgeAd);
    if (bolgeHarita.has(anahtar)) {
      console.log('Bölge: ' + bolgeAd + ' → mevcut');
      continue;
    }
    if (prova) {
      bolgeHarita.set(anahtar, { id: 'PROVA-' + anahtar, name: bolgeAd });
      yeniBolge++;
      console.log('Bölge: ' + bolgeAd + ' → oluşturulacak (prova)');
      continue;
    }
    const r = await istek('POST', BOLGE_YOL, { name: bolgeAd });
    if (r.durum === 200 && r.json && r.json.region && r.json.region.id) {
      bolgeHarita.set(anahtar, { id: String(r.json.region.id), name: String(r.json.region.name) });
      yeniBolge++;
      console.log('Bölge: ' + bolgeAd + ' → oluşturuldu');
    } else if (r.durum === 422) {
      // Arada başkası oluşturmuş olabilir: listeyi tazele, sonra karar ver
      const yeniden = await bolgeListesi(istek, BOLGE_YOL);
      bolgeHarita.clear();
      for (const b of yeniden) {
        const k = trKey(String(b.name));
        if (!bolgeHarita.has(k)) bolgeHarita.set(k, { id: String(b.id), name: String(b.name) });
      }
      if (!bolgeHarita.has(anahtar)) throw new Error('Bölge oluşturulamadı (422): ' + bolgeAd);
    } else {
      throw new Error('Bölge oluşturulamadı: HTTP ' + r.durum);
    }
  }
  for (const k of kayitlar) k.bolgeId = bolgeHarita.get(trKey(k.bolgeAd)).id;

  // ---- 5) Mevcut müşteriler ----
  const mevcut = await musterileriGetir(istek, MUSTERI_YOL);
  const canliAnahtarlar = anahtarSeti(mevcut);

  // ---- 6) Aktarım ----
  let eklenen = 0;
  let zatenVar = 0;
  let canliHata = 0;
  let telefonAktarilamadi = 0;
  let ardisikBeklenmeyen = 0;
  const islemHatalari = [];
  let durdu = false;

  for (let i = 0; i < kayitlar.length; i++) {
    const k = kayitlar[i];
    if (aramaAnahtarlari(k.ad, k.telefon, k.bolgeId).some((a) => canliAnahtarlar.has(a))) {
      zatenVar++;
      continue;
    }
    if (prova) {
      eklenen++; // eklenecek
      continue;
    }

    const govde = { name: k.ad, region_id: k.bolgeId, notes: k.not };
    if (k.telefon !== null) govde.phone = k.telefon;
    if (k.adres !== '') govde.address = k.adres;

    let r = await istek('POST', MUSTERI_YOL, govde);
    let telefonsuz = false;

    // API telefon kuralına takılırsa (10-13 hane) müşteriyi telefonsuz aktar;
    // kayıp sessiz kalmasın: sayılır ve raporda belirtilir.
    if (r.durum === 422 && govde.phone !== undefined && telefonHatasi(r.json)) {
      delete govde.phone;
      r = await istek('POST', MUSTERI_YOL, govde);
      telefonsuz = r.durum === 200;
    }

    if (r.durum === 401) {
      throw new Error('Oturum düştü (401); durduruldu.');
    }
    if (r.durum === 200 && r.json && r.json.customer) {
      eklenen++;
      if (telefonsuz) {
        telefonAktarilamadi++;
      }
      canliAnahtarlar.add(musteriAnahtari(k.ad, telefonsuz ? null : k.telefon, k.bolgeId));
      ardisikBeklenmeyen = 0;
    } else if (r.durum === 422) {
      canliHata++;
      islemHatalari.push({ satir: k.satirNo, neden: 'doğrulama (422): ' + alanOzeti(r.json) });
      ardisikBeklenmeyen = 0; // beklenen doğrulama hatası
    } else {
      canliHata++;
      ardisikBeklenmeyen++;
      islemHatalari.push({ satir: k.satirNo, neden: 'HTTP ' + r.durum });
      if (ardisikBeklenmeyen >= ARDISIK_HATA_SINIRI) {
        console.error('Ard arda ' + ARDISIK_HATA_SINIRI + ' beklenmeyen hata; durduruldu.');
        durdu = true;
        break;
      }
    }

    if ((i + 1) % 10 === 0 || i + 1 === kayitlar.length) {
      console.log('İşlenen: ' + (i + 1) + '/' + kayitlar.length +
        ' · eklenen ' + eklenen + ' · atlanan ' + zatenVar + ' · hata ' + canliHata);
    }
  }

  // ---- 7) Doğrulama: hedeflerin hepsi canlıda var mı? ----
  let dogrulama = null;
  if (!prova && !durdu) {
    const sonListe = await musterileriGetir(istek, MUSTERI_YOL);
    const sonSet = anahtarSeti(sonListe);
    const eksik = kayitlar.filter((k) =>
      !aramaAnahtarlari(k.ad, k.telefon, k.bolgeId).some((a) => sonSet.has(a)));
    dogrulama = { hedef: kayitlar.length, bulunan: kayitlar.length - eksik.length, eksik };
  }

  // ---- 8) Özet (yalnız sayılar) ----
  const sure = Math.round((Date.now() - baslangic) / 1000);
  console.log('');
  console.log('=== Gökmeydan müşteri aktarımı (' + (prova ? 'PROVA · yazma yok' : 'CANLI') + ') ===');
  console.log('Veri satırı           : ' + satirlar.length);
  console.log('Okunan                : ' + okunan);
  console.log('Tekil kayıt           : ' + tekil);
  console.log('Bölge                 : ' + kullanilanBolgeler.length + ' kullanıldı (' +
    kullanilanBolgeler.join(', ') + '), ' + yeniBolge + ' oluşturuldu');
  console.log('Canlıdaki mevcut      : ' + mevcut.length);
  console.log((prova ? 'Eklenecek             : ' : 'Eklenen               : ') + eklenen);
  console.log('Atlanan               : ' + (dosyaIcindeYinelenen + zatenVar));
  console.log('  dosya içi yinelenen : ' + dosyaIcindeYinelenen);
  console.log('  canlıda var         : ' + zatenVar);
  console.log('Telefonu aktarılamayan: ' + telefonAktarilamadi);
  console.log('Telefon API kuralı dışı: ' + apiTelefonKuraliDisi + ' (aktarımda telefonsuz denenecek)');
  console.log('Hatalı (ayıklama)     : ' + hatali);
  console.log('Hatalı (canlı)        : ' + canliHata);
  for (const [neden, sayi] of hatalar) console.log('  - ' + neden + ': ' + sayi);
  for (const h of islemHatalari) console.log('  - satır ' + h.satir + ': ' + h.neden);
  if (dogrulama) {
    console.log('Doğrulama             : hedef ' + dogrulama.hedef + ' · bulunan ' +
      dogrulama.bulunan + ' · eksik ' + dogrulama.eksik.length);
    if (dogrulama.eksik.length > 0) {
      console.log('  eksik satırlar      : ' + dogrulama.eksik.map((k) => k.satirNo).join(', '));
    }
  }
  console.log('Süre                  : ' + sure + ' sn');

  if (durdu || hatali > 0 || canliHata > 0 || (dogrulama && dogrulama.eksik.length > 0)) {
    process.exitCode = 1;
  }
}

main().catch((e) => {
  console.error('DURDURULDU: ' + (e && e.message ? e.message : e));
  process.exitCode = 1;
});
