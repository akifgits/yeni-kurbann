/* ============================================================
   tara.js canlı yedek döngüsü testi (Node + vm)
   ------------------------------------------------------------
   Gerçek tarayıcı yerine küçük bir sahne kurulur: sahte video,
   sahte tuval ve QrOku. Video karesi Qr.php'nin ürettiği matristen
   çizilir; döngü kareyi yakalayıp çözmelidir.

   Çalıştırma: node tests/tara-canli-test.js
   PHP yolu: PHP_BIN ortam değişkeni (yoksa "php" PATH'te olmalı).
   ============================================================ */
'use strict';

const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const vm = require('vm');
const { execFileSync } = require('child_process');

const QrOku = require('../app/public/js/qr-oku.js');
const kok = path.resolve(__dirname, '..');
const php = process.env.PHP_BIN || 'php';
const gecici = fs.mkdtempSync(path.join(os.tmpdir(), 'tara-canli-'));

function phpQrMatris(veri) {
  const betik = path.join(gecici, 'qr-' + Math.random().toString(16).slice(2) + '.php');
  fs.writeFileSync(betik, `<?php
$veri = base64_decode('${Buffer.from(veri, 'utf8').toString('base64')}');
require ${JSON.stringify(path.join(kok, 'app/src/AppError.php'))};
require ${JSON.stringify(path.join(kok, 'app/src/Qr.php'))};
echo json_encode(Qr::matris($veri));
`);
  try {
    return JSON.parse(execFileSync(php, [betik], { encoding: 'utf8' }));
  } finally {
    fs.unlinkSync(betik);
  }
}

/** Matrisi w x h RGBA görüntüye çizer (sessiz alan 4 modül). */
function matrisRgba(matris, w, h) {
  const n = matris.length;
  const sessiz = 4;
  const toplam = n + sessiz * 2;
  const olcek = Math.max(1, Math.floor(Math.min(w, h) / toplam));
  const qrPx = toplam * olcek;
  const ofsX = Math.floor((w - qrPx) / 2);
  const ofsY = Math.floor((h - qrPx) / 2);
  const data = new Uint8ClampedArray(w * h * 4).fill(255);
  for (let y = 0; y < n; y++) {
    for (let x = 0; x < n; x++) {
      if (!matris[y][x]) continue;
      for (let dy = 0; dy < olcek; dy++) {
        for (let dx = 0; dx < olcek; dx++) {
          const px = ofsX + (x + sessiz) * olcek + dx;
          const py = ofsY + (y + sessiz) * olcek + dy;
          if (px >= w || py >= h) continue;
          const j = (py * w + px) * 4;
          data[j] = data[j + 1] = data[j + 2] = 0;
        }
      }
    }
  }
  return data;
}

/**
 * tara.js'yi sahte sahneye yükler ve donguKare'yi sınırlı sayıda kare ile koşturur.
 */
async function kostur(matris, secenek = {}) {
  const { hata = false, saatAdim = 500, tur = 15 } = secenek;
  const bulunan = [];
  const mesajlar = [];
  const kuyruk = [];
  let durdu = false;
  let kareSayisi = 0;
  let saat = 0;

  const ctx = {
    sonVeri: null,
    drawImage(video, dx, dy, w, h) {
      if (hata) throw new Error('sahte kare hatası');
      kareSayisi++;
      this.sonVeri = matrisRgba(matris, w, h);
    },
    getImageData(x, y, w, h) {
      return { data: this.sonVeri, width: w, height: h };
    }
  };
  const tuval = { width: 0, height: 0, getContext: () => ctx };
  const video = { readyState: 2, videoWidth: 96, videoHeight: 96 };

  const baglam = {
    QrOku,
    TextDecoder,
    console,
    document: {
      createElement: (etiket) => (etiket === 'canvas' ? tuval : {}),
      getElementById: () => null,
      body: { appendChild() {} }
    },
    window: { isSecureContext: true },
    navigator: { mediaDevices: { getUserMedia: async () => ({ getTracks: () => [] }) } },
    requestAnimationFrame: (cb) => { kuyruk.push(cb); return kuyruk.length; },
    cancelAnimationFrame: () => {},
    Date: { now: () => (saat += saatAdim) },
    URL: { createObjectURL: () => 'blob:test', revokeObjectURL: () => {} },
    Image: function () {},
    setTimeout
  };
  baglam.globalThis = baglam;
  vm.createContext(baglam);

  const kaynak = fs.readFileSync(path.join(kok, 'app/public/js/tara.js'), 'utf8')
    + '\n;globalThis.__KameraTara = KameraTara;';
  vm.runInContext(kaynak, baglam);

  const K = baglam.__KameraTara;
  K.bulguyuIsle = (raw) => { bulunan.push(raw); K.bitti = true; };
  K.durdur = () => { durdu = true; };
  K.donguKare(video, (m) => mesajlar.push(m), () => {});

  for (let i = 0; i < tur; i++) {
    const cb = kuyruk.shift();
    if (!cb) break;
    await cb();
    if (K.bitti || durdu) break;
  }
  return { bulunan, mesajlar, durdu, kareSayisi, bitti: K.bitti };
}

let gecti = 0;
let kaldi = 0;
async function t(ad, fn) {
  try {
    await fn();
    gecti++;
    console.log('  ✓ ' + ad);
  } catch (e) {
    kaldi++;
    console.log('  ✗ ' + ad + '\n     ' + (e && e.message ? e.message : e));
  }
}

(async () => {
  const veri = 'https://ckurban.liveblog365.com/etiket/123e4567-e89b-12d3-a456-426614174000';
  const matris = phpQrMatris(veri);

  console.log('\n[Canlı yedek döngüsü]');
  await t('video karesi çözülünce etiket işlenir', async () => {
    const s = await kostur(matris);
    assert.deepStrictEqual(s.bulunan, [veri]);
    assert.strictEqual(s.bitti, true);
    assert.strictEqual(s.kareSayisi, 1, 'ilk karede tek yakalama beklenirdi');
  });

  await t('kare aralığı sınırlı: 10 karede en fazla 2 yakalama', async () => {
    const bos = Array.from({ length: 21 }, () => new Array(21).fill(0));
    const s = await kostur(bos, { saatAdim: 100, tur: 10 });
    assert.strictEqual(s.kareSayisi, 2, 'yakalama sayısı: ' + s.kareSayisi);
    assert.strictEqual(s.bulunan.length, 0);
  });

  await t('kare yakalama sürekli hata verirse nazikçe durur', async () => {
    const s = await kostur(matris, { hata: true, tur: 15 });
    assert.strictEqual(s.durdu, true);
    assert.ok(s.mesajlar.some(m => m.includes('kare alınamadı')), 'uyarı mesajı yok');
  });

  fs.rmSync(gecici, { recursive: true, force: true });
  console.log('\n' + '='.repeat(50));
  console.log('GEÇTİ: ' + gecti + '   KALDI: ' + kaldi);
  console.log('='.repeat(50));
  process.exit(kaldi === 0 ? 0 : 1);
})();
