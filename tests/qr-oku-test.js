/* ============================================================
   qr-oku.js doğrulama testi (Node)
   ------------------------------------------------------------
   QR matrislerini ve PNG'lerini projenin kendi üreticisi (Qr.php)
   üretir; çözücü bunları geri okumalıdır. Fotoğraf yolunu taklit
   etmek için matris, gürültülü/ bulanık / döndürülmüş görüntüye
   çizilir ve QrOku.goruntuVerisiCoz ile çözülür.

   Çalıştırma: node tests/qr-oku-test.js
   PHP yolu: PHP_BIN ortam değişkeni (yoksa "php" PATH'te olmalı).
   ============================================================ */
'use strict';

const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const zlib = require('zlib');
const { execFileSync } = require('child_process');

const QrOku = require('../app/public/js/qr-oku.js');

const php = process.env.PHP_BIN || 'php';
const uygulama = path.resolve(__dirname, '..');
const gecici = fs.mkdtempSync(path.join(os.tmpdir(), 'qr-oku-'));

/** Qr.php'den matris: 0/1 sayı dizisi (JSON). */
function phpQrMatris(veri) {
  const betik = path.join(gecici, 'qr-' + Math.random().toString(16).slice(2) + '.php');
  fs.writeFileSync(betik, `<?php
$veri = base64_decode('${Buffer.from(veri, 'utf8').toString('base64')}');
require ${JSON.stringify(path.join(uygulama, 'app/src/AppError.php'))};
require ${JSON.stringify(path.join(uygulama, 'app/src/Qr.php'))};
echo json_encode(Qr::matris($veri));
`);
  try {
    return JSON.parse(execFileSync(php, [betik], { encoding: 'utf8' }));
  } finally {
    fs.unlinkSync(betik);
  }
}

/** Qr.php'nin PNG'si: 1 bit gri, filtre 0. RGBA görüntüye çevirir. */
function phpQrPng(veri, modulPx, tuvalPx) {
  const betik = path.join(gecici, 'png-' + Math.random().toString(16).slice(2) + '.php');
  fs.writeFileSync(betik, `<?php
$veri = base64_decode('${Buffer.from(veri, 'utf8').toString('base64')}');
require ${JSON.stringify(path.join(uygulama, 'app/src/AppError.php'))};
require ${JSON.stringify(path.join(uygulama, 'app/src/Qr.php'))};
echo base64_encode(Qr::png($veri, ${modulPx}, 4, ${tuvalPx}));
`);
  let png;
  try {
    png = Buffer.from(execFileSync(php, [betik], { encoding: 'utf8' }), 'base64');
  } finally {
    fs.unlinkSync(betik);
  }
  return pngToRgba(png);
}

function pngToRgba(png) {
  let konum = 8;
  let genislik = 0;
  let yukseklik = 0;
  const idat = [];
  while (konum < png.length) {
    const uzunluk = png.readUInt32BE(konum);
    const tur = png.toString('ascii', konum + 4, konum + 8);
    const veri = png.subarray(konum + 8, konum + 8 + uzunluk);
    if (tur === 'IHDR') {
      genislik = veri.readUInt32BE(0);
      yukseklik = veri.readUInt32BE(4);
      assert.strictEqual(veri[8], 1, 'PNG bit derinliği 1 olmalı');
      assert.strictEqual(veri[9], 0, 'PNG gri olmalı');
    } else if (tur === 'IDAT') {
      idat.push(veri);
    }
    konum += 12 + uzunluk;
  }
  const ham = zlib.inflateSync(Buffer.concat(idat));
  const satirBayt = Math.ceil(genislik / 8);
  const rgba = new Uint8ClampedArray(genislik * yukseklik * 4);
  let p = 0;
  for (let y = 0; y < yukseklik; y++) {
    const filtre = ham[p++];
    assert.strictEqual(filtre, 0, 'PNG filtresi 0 olmalı');
    for (let x = 0; x < genislik; x++) {
      const bayt = ham[p + (x >> 3)];
      const beyaz = (bayt >> (7 - (x & 7))) & 1;
      const v = beyaz ? 255 : 0;
      const j = (y * genislik + x) * 4;
      rgba[j] = rgba[j + 1] = rgba[j + 2] = v;
      rgba[j + 3] = 255;
    }
    p += satirBayt;
  }
  return { data: rgba, width: genislik, height: yukseklik };
}

/** Matrisi RGBA görüntüye çizer (her modül ölçek px, sessiz alan modül cinsinden). */
function matrisGorsel(matris, olcek, sessiz) {
  const n = matris.length;
  const boy = (n + 2 * sessiz) * olcek;
  const data = new Uint8ClampedArray(boy * boy * 4).fill(255);
  for (let i = 3; i < data.length; i += 4) data[i] = 255;
  for (let y = 0; y < n; y++) {
    for (let x = 0; x < n; x++) {
      if (!matris[y][x]) continue;
      for (let dy = 0; dy < olcek; dy++) {
        for (let dx = 0; dx < olcek; dx++) {
          const px = (x + sessiz) * olcek + dx;
          const py = (y + sessiz) * olcek + dy;
          const j = (py * boy + px) * 4;
          data[j] = data[j + 1] = data[j + 2] = 0;
        }
      }
    }
  }
  return { data, width: boy, height: boy };
}

function dondur(matris) {
  const n = matris.length;
  return matris.map((satir, y) => satir.map((_, x) => matris[n - 1 - x][y]));
}

function gurultu(gorsel, miktar, tohum) {
  const data = gorsel.data.slice();
  let s = tohum;
  const rastgele = () => {
    s = (s * 1103515245 + 12345) & 0x7fffffff;
    return s / 0x7fffffff;
  };
  for (let i = 0; i < data.length; i += 4) {
    const fark = Math.round((rastgele() - 0.5) * 2 * miktar);
    data[i] = Math.max(0, Math.min(255, data[i] + fark));
    data[i + 1] = Math.max(0, Math.min(255, data[i + 1] + fark));
    data[i + 2] = Math.max(0, Math.min(255, data[i + 2] + fark));
  }
  return { data, width: gorsel.width, height: gorsel.height };
}

function bulaniklastir(gorsel) {
  const { data, width, height } = gorsel;
  const cikti = new Uint8ClampedArray(data.length);
  for (let y = 0; y < height; y++) {
    for (let x = 0; x < width; x++) {
      let toplam = 0;
      let sayi = 0;
      for (let dy = -1; dy <= 1; dy++) {
        for (let dx = -1; dx <= 1; dx++) {
          const qx = x + dx;
          const qy = y + dy;
          if (qx < 0 || qy < 0 || qx >= width || qy >= height) continue;
          toplam += data[(qy * width + qx) * 4];
          sayi++;
        }
      }
      const j = (y * width + x) * 4;
      const v = toplam / sayi;
      cikti[j] = cikti[j + 1] = cikti[j + 2] = v;
      cikti[j + 3] = 255;
    }
  }
  return { data: cikti, width, height };
}

/** İşlev deseni olmayan rastgele modülleri bozar (Reed-Solomon sınaması). */
function boz(matris, adet, tohum) {
  const kopya = matris.map(s => s.slice());
  const n = matris.length;
  let s = tohum;
  const rastgele = () => {
    s = (s * 1103515245 + 12345) & 0x7fffffff;
    return s / 0x7fffffff;
  };
  let kalan = adet;
  while (kalan > 0) {
    const y = 9 + Math.floor(rastgele() * (n - 17));
    const x = 9 + Math.floor(rastgele() * (n - 17));
    kopya[y][x] ^= 1;
    kalan--;
  }
  return kopya;
}

// ---------------------------------------------------------------------------
const ornekler = [
  ['kısa etiket', 'https://ckurban.liveblog365.com/etiket/123e4567-e89b-12d3-a456-426614174000'],
  ['kısa adres', 'Kısa Sokak 1'],
  ['uzun Türkçe adres', 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent('Şükrü Çiğdem Mahallesi Gül Sokak No:12 Daire:3 Odunpazarı Eskişehir')],
  ['tek bayt', 'A'],
  ['sınır uzunluğu', 'Uzun adres ' + 'x'.repeat(170)],
];

let gecti = 0;
let kaldi = 0;
function t(ad, fn) {
  try {
    fn();
    gecti++;
    console.log('  ✓ ' + ad);
  } catch (e) {
    kaldi++;
    console.log('  ✗ ' + ad + '\n     ' + (e && e.message ? e.message : e));
  }
}

console.log('\n[Matris çözümü]');
for (const [ad, veri] of ornekler) {
  const matris = phpQrMatris(veri);
  t(ad + ' (sürüm ' + ((matris.length - 17) / 4) + ') doğrudan matristen', () => {
    assert.strictEqual(QrOku.matrisCoz(matris), veri);
  });
  t(ad + ' 3 modül bozulunca RS düzeltir', () => {
    assert.strictEqual(QrOku.matrisCoz(boz(matris, 3, 7)), veri);
  });
}

console.log('\n[Görüntü çözümü: sentetik fotoğraf]');
for (const [ad, veri] of ornekler) {
  const matris = phpQrMatris(veri);
  t(ad + ' düz görüntüden', () => {
    assert.strictEqual(QrOku.goruntuVerisiCoz(matrisGorsel(matris, 4, 4)), veri);
  });
  t(ad + ' 90° döndürülmüş görüntüden', () => {
    assert.strictEqual(QrOku.goruntuVerisiCoz(matrisGorsel(dondur(matris), 4, 4)), veri);
  });
  t(ad + ' gürültü + bulanıklık', () => {
    const g = bulaniklastir(gurultu(matrisGorsel(matris, 5, 4), 28, 11));
    assert.strictEqual(QrOku.goruntuVerisiCoz(g), veri);
  });
}

console.log('\n[Görüntü çözümü: Qr.php PNG çıktısı]');
for (const [ad, veri] of [ornekler[0], ornekler[2]]) {
  t(ad + ' 130 px tuval PNG\'den', () => {
    assert.strictEqual(QrOku.goruntuVerisiCoz(phpQrPng(veri, 2, 130)), veri);
  });
}

console.log('\n[Sayfa bağlantıları]');
t('index.html tara.js ve qr-oku.js betiklerini yüklüyor', () => {
  const html = fs.readFileSync(path.join(uygulama, 'app/public/index.html'), 'utf8');
  assert.ok(/src="js\/qr-oku\.js/.test(html), 'qr-oku.js etiketi yok');
  assert.ok(/src="js\/tara\.js/.test(html), 'tara.js etiketi yok');
});

console.log('\n[Okunamayan girdi güvenli döner]');
t('boş görüntü null döner', () => {
  assert.strictEqual(QrOku.goruntuVerisiCoz({ data: new Uint8ClampedArray(100 * 100 * 4).fill(255), width: 100, height: 100 }), null);
});
t('geçersiz matris null döner', () => {
  assert.strictEqual(QrOku.matrisCoz([[0, 1], [1, 0]]), null);
});

fs.rmSync(gecici, { recursive: true, force: true });

console.log('\n' + '='.repeat(50));
console.log('GEÇTİ: ' + gecti + '   KALDI: ' + kaldi);
console.log('='.repeat(50));
process.exit(kaldi === 0 ? 0 : 1);
