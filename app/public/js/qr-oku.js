/* ============================================================
   ÇATI Kurban — fotoğraftan QR okuma (saf JS, harici kod yok)
   ------------------------------------------------------------
   Neden: iPhone/iPad (Safari, Chrome dahil hepsi WebKit) BarcodeDetector
   API'sini varsayılan olarak sunmaz. Fotoğraf yedeğinin iOS'ta da
   çalışması için QR çözücü kendi yazıldı.

   Kapsam: bu uygulamanın ürettiği QR'lar (Qr.php) ile aynı sözleşme:
   ECC seviyesi M, sürüm 1-10 (21x21 ... 57x57 modül). Başka bir QR
   gelirse sessizce okunamaz sayılır (hata mesajı çağıran tarafta).

   Giriş noktaları:
     QrOku.matrisCoz(matris)        -> metin | null  (0/1 ya da false/true matris)
     QrOku.goruntuVerisiCoz(veri)   -> metin | null  ({data: RGBA, width, height})
   ============================================================ */
'use strict';

const QrOku = (function () {
  /* ---------------- GF(256) ---------------- */
  // QR, 0x11D indirgenemez polinomunu kullanır (Qr.php'deki gfCarp ile aynı).
  const GF = (function () {
    const us = new Array(512).fill(0);
    const log = new Array(256).fill(0);
    let x = 1;
    for (let i = 0; i < 255; i++) {
      us[i] = x;
      log[x] = i;
      x <<= 1;
      if (x & 0x100) x ^= 0x11d;
    }
    for (let i = 255; i < 512; i++) us[i] = us[i - 255];
    return {
      us,
      log,
      carp(a, b) { return (a === 0 || b === 0) ? 0 : us[log[a] + log[b]]; },
      ters(a) { return a === 0 ? 0 : us[255 - log[a]]; }
    };
  })();

  /* ---------------- QR tabloları (Qr.php ile aynı, ECC M) ---------------- */
  // Sürüm => [toplam kod kelimesi, EC kelimesi/blok, blok sayısı, veri kelimesi]
  const TABLO = {
    1: [26, 10, 1, 16],
    2: [44, 16, 1, 28],
    3: [70, 26, 1, 44],
    4: [100, 18, 2, 64],
    5: [134, 24, 2, 86],
    6: [172, 16, 4, 108],
    7: [196, 18, 4, 124],
    8: [242, 22, 4, 154],
    9: [292, 22, 5, 182],
    10: [346, 26, 5, 216]
  };

  // Hizalama desen merkezleri (Qr.php HIZALAMA ile aynı)
  const HIZALAMA = {
    1: [], 2: [6, 18], 3: [6, 22], 4: [6, 26], 5: [6, 30],
    6: [6, 34], 7: [6, 22, 38], 8: [6, 24, 42], 9: [6, 26, 46], 10: [6, 28, 50]
  };

  /* ---------------- Format bilgisi ---------------- */
  // 5 bit veri (2 bit ECC + 3 bit maske) → 15 bit BCH; 0x5412 ile maskelenir.
  function bch15(veri) {
    let d = veri << 10;
    for (let i = 14; i >= 10; i--) {
      if ((d >> i) & 1) d ^= 0x537 << (i - 10);
    }
    return ((veri << 10) | d) ^ 0x5412;
  }

  const FORMAT_HARITA = (function () {
    const m = new Map();
    for (let veri = 0; veri < 32; veri++) m.set(bch15(veri), veri);
    return m;
  })();

  // İki kopya aynı 15 bit değeri taşır; en yakın geçerli sözcük seçilir (≤3 bit).
  function formatOku(m, n) {
    const kopya1 = [
      [8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8],
      [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]
    ];
    const kopya2 = [];
    for (let i = 0; i < 8; i++) kopya2.push([8, n - 1 - i]);
    for (let i = 8; i < 15; i++) kopya2.push([n - 15 + i, 8]);

    function deger(konumlar) {
      let v = 0;
      for (const [y, x] of konumlar) v = (v << 1) | (m[y][x] ? 1 : 0);
      return v;
    }

    let enIyi = null;
    let enIyiMesafe = 99;
    for (const v of [deger(kopya1), deger(kopya2)]) {
      for (const [kod, veri] of FORMAT_HARITA) {
        let fark = v ^ kod;
        let mesafe = 0;
        while (fark) { mesafe += fark & 1; fark >>= 1; }
        if (mesafe < enIyiMesafe) { enIyiMesafe = mesafe; enIyi = veri; }
      }
    }
    if (enIyi === null || enIyiMesafe > 3) return null;
    return { ecc: (enIyi >> 3) & 3, maske: enIyi & 7 };
  }

  /* ---------------- İşlev deseni maskesi ---------------- */
  // Bulucu, zamanlama, hizalama, format, sürüm ve karanlık modül hücreleri.
  function islevMaskesi(n, surum) {
    const r = Array.from({ length: n }, () => new Uint8Array(n));
    const isaretle = (y, x) => {
      if (y >= 0 && y < n && x >= 0 && x < n) r[y][x] = 1;
    };

    for (const [bx, by] of [[0, 0], [n - 7, 0], [0, n - 7]]) {
      for (let y = -1; y <= 7; y++) {
        for (let x = -1; x <= 7; x++) isaretle(by + y, bx + x);
      }
    }
    for (let i = 8; i < n - 8; i++) {
      isaretle(6, i);
      isaretle(i, 6);
    }
    for (const cy of HIZALAMA[surum]) {
      for (const cx of HIZALAMA[surum]) {
        if ((cx === 6 && cy === 6) || (cx === 6 && cy === n - 7) || (cx === n - 7 && cy === 6)) continue;
        for (let y = -2; y <= 2; y++) {
          for (let x = -2; x <= 2; x++) isaretle(cy + y, cx + x);
        }
      }
    }
    isaretle(n - 8, 8);
    for (let i = 0; i <= 8; i++) {
      isaretle(8, i);
      isaretle(i, 8);
    }
    for (let i = 0; i < 8; i++) {
      isaretle(8, n - 1 - i);
      isaretle(n - 1 - i, 8);
    }
    if (surum >= 7) {
      for (let i = 0; i < 18; i++) {
        const satir = Math.floor(i / 3);
        const sutun = i % 3;
        isaretle(n - 11 + sutun, satir);
        isaretle(satir, n - 11 + sutun);
      }
    }
    return r;
  }

  function maskeVar(maske, y, x) {
    switch (maske) {
      case 0: return (y + x) % 2 === 0;
      case 1: return y % 2 === 0;
      case 2: return x % 3 === 0;
      case 3: return (y + x) % 3 === 0;
      case 4: return (Math.floor(y / 2) + Math.floor(x / 3)) % 2 === 0;
      case 5: return ((y * x) % 2 + (y * x) % 3) === 0;
      case 6: return (((y * x) % 2 + (y * x) % 3) % 2) === 0;
      case 7: return (((y + x) % 2 + (y * x) % 3) % 2) === 0;
      default: return false;
    }
  }

  /* ---------------- Reed-Solomon düzeltme ---------------- */
  // Katsayılar küçük dereceden büyüğe: p(x) = p[0] + p[1]x + ...
  function polDeger(p, x) {
    let s = 0;
    for (let i = p.length - 1; i >= 0; i--) s = GF.carp(s, x) ^ p[i];
    return s;
  }

  // Berlekamp-Massey: hata konum polinomu (küçük dereceden büyüğe).
  function hataBulucu(sendrom, ecAdet) {
    let C = [1];
    let B = [1];
    let L = 0;
    let m = 1;
    let b = 1;
    for (let n = 0; n < ecAdet; n++) {
      let d = sendrom[n];
      for (let i = 1; i <= L; i++) d ^= GF.carp(C[i] || 0, sendrom[n - i]);
      if (d === 0) { m++; continue; }
      const eskiC = C.slice();
      const katsayi = GF.carp(d, GF.ters(b));
      for (let i = 0; i < B.length; i++) {
        const j = i + m;
        C[j] = (C[j] || 0) ^ GF.carp(katsayi, B[i]);
      }
      if (2 * L <= n) {
        L = n + 1 - L;
        B = eskiC;
        b = d;
        m = 1;
      } else {
        m++;
      }
    }
    C.length = L + 1;
    return C;
  }

  function rsDuzelt(kelime, ecAdet) {
    // Kod kelimeleri en yüksek dereceden gelir; polinom matematiği için
    // en düşük derece başa alınır (p[0] = son kod kelimesi).
    const alinan = kelime.slice().reverse();
    const sendrom = new Array(ecAdet);
    let temiz = true;
    for (let i = 0; i < ecAdet; i++) {
      sendrom[i] = polDeger(alinan, GF.us[i]);
      if (sendrom[i] !== 0) temiz = false;
    }
    if (temiz) return kelime;

    const bulucu = hataBulucu(sendrom, ecAdet);
    const derece = bulucu.length - 1;
    if (derece === 0) return null;

    // Chien: kökler X^-1; her kök bir hata konumu (p dizisinde derece).
    const konumlar = [];
    for (let poz = 0; poz < alinan.length; poz++) {
      const X = GF.us[poz];
      if (polDeger(bulucu, GF.ters(X)) === 0) konumlar.push({ indeks: poz, X });
    }
    if (konumlar.length !== derece) return null;

    // Omega = (S * bulucu) mod x^ec
    const omega = new Array(ecAdet).fill(0);
    for (let i = 0; i < ecAdet; i++) {
      let v = 0;
      for (let j = 0; j <= derece && j <= i; j++) v ^= GF.carp(bulucu[j], sendrom[i - j]);
      omega[i] = v;
    }

    for (let k = 0; k < konumlar.length; k++) {
      const { indeks, X } = konumlar[k];
      const Xi = GF.ters(X);
      let payda = 1;
      for (let j = 0; j < konumlar.length; j++) {
        if (j === k) continue;
        payda = GF.carp(payda, 1 ^ GF.carp(konumlar[j].X, Xi));
      }
      const e = GF.carp(polDeger(omega, Xi), GF.ters(payda));
      alinan[indeks] ^= e;
    }

    // Sağlama: düzeltilmiş kelimenin sendromları sıfır olmalı.
    for (let i = 0; i < ecAdet; i++) {
      if (polDeger(alinan, GF.us[i]) !== 0) return null;
    }
    return alinan.reverse();
  }

  /* ---------------- Matris çözümü ---------------- */
  function matrisCoz(girdi) {
    const n = girdi.length;
    if (n < 21 || n > 57 || (n - 17) % 4 !== 0) return null;
    if (girdi.some(s => s.length !== n)) return null;
    const surum = (n - 17) / 4;
    const m = girdi.map(s => s.map(v => (v === true || v === 1) ? 1 : 0));

    const fmt = formatOku(m, n);
    if (!fmt) return null;
    if (fmt.ecc !== 0) return null; // ECC M değil: bu uygulamanın QR'ı değil

    const islev = islevMaskesi(n, surum);
    const bitler = [];
    let yukari = true;
    for (let sutun = n - 1; sutun > 0; sutun -= 2) {
      if (sutun === 6) sutun--;
      for (let s = 0; s < n; s++) {
        const satir = yukari ? n - 1 - s : s;
        for (let k = 0; k < 2; k++) {
          const x = sutun - k;
          if (islev[satir][x]) continue;
          bitler.push(m[satir][x] ^ (maskeVar(fmt.maske, satir, x) ? 1 : 0));
        }
      }
      yukari = !yukari;
    }

    const kelimeler = [];
    for (let i = 0; i + 8 <= bitler.length; i += 8) {
      let v = 0;
      for (let j = 0; j < 8; j++) v = (v << 1) | bitler[i + j];
      kelimeler.push(v);
    }

    const [toplam, ecAdet, blokSayisi, veriKelime] = TABLO[surum];
    if (kelimeler.length < toplam) return null;

    // Bloklara ayır (Qr.php'deki serpiştirmenin tersi).
    const kisa = Math.floor(veriKelime / blokSayisi);
    const uzunSayisi = veriKelime % blokSayisi;
    const blokBoy = [];
    for (let b = 0; b < blokSayisi; b++) blokBoy.push(kisa + (b >= blokSayisi - uzunSayisi ? 1 : 0));
    const veriler = blokBoy.map(boy => new Array(boy));
    let konum = 0;
    for (let i = 0; i < kisa + 1; i++) {
      for (let b = 0; b < blokSayisi; b++) {
        if (i < blokBoy[b]) veriler[b][i] = kelimeler[konum++];
      }
    }
    const ecler = blokBoy.map(() => new Array(ecAdet));
    for (let i = 0; i < ecAdet; i++) {
      for (let b = 0; b < blokSayisi; b++) ecler[b][i] = kelimeler[konum++];
    }

    const veriKelimeleri = [];
    for (let b = 0; b < blokSayisi; b++) {
      const duzeltilmis = rsDuzelt(veriler[b].concat(ecler[b]), ecAdet);
      if (duzeltilmis === null) return null;
      for (let i = 0; i < blokBoy[b]; i++) veriKelimeleri.push(duzeltilmis[i]);
    }

    return segmentleriCoz(veriKelimeleri, surum);
  }

  const ALFAS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';

  function segmentleriCoz(kelimeler, surum) {
    let bit = 0;
    const toplamBit = kelimeler.length * 8;
    const oku = (adet) => {
      let v = 0;
      for (let i = 0; i < adet; i++) {
        if (bit >= toplamBit) throw new Error('bit bitti');
        const bayt = kelimeler[bit >> 3];
        v = (v << 1) | ((bayt >> (7 - (bit & 7))) & 1);
        bit++;
      }
      return v;
    };
    const baytlariCoz = (baytlar) => {
      if (typeof TextDecoder !== 'undefined') {
        return new TextDecoder('utf-8').decode(Uint8Array.from(baytlar));
      }
      return baytlar.map(b => String.fromCharCode(b)).join('');
    };

    let metin = '';
    try {
      while (bit + 4 <= toplamBit) {
        const mod = oku(4);
        if (mod === 0) break;
        if (mod === 4) {
          const adet = oku(surum <= 9 ? 8 : 16);
          const baytlar = [];
          for (let i = 0; i < adet; i++) baytlar.push(oku(8));
          metin += baytlariCoz(baytlar);
        } else if (mod === 2) {
          const adet = oku(surum <= 9 ? 9 : 11);
          for (let i = 0; i < adet; i += 2) {
            if (i + 1 < adet) {
              const v = oku(11);
              metin += ALFAS[Math.floor(v / 45)] + ALFAS[v % 45];
            } else {
              metin += ALFAS[oku(6)];
            }
          }
        } else if (mod === 1) {
          const adet = oku(surum <= 9 ? 10 : 12);
          for (let i = 0; i + 3 <= adet; i += 3) metin += String(oku(10)).padStart(3, '0');
          const kalan = adet % 3;
          if (kalan === 2) metin += String(oku(7)).padStart(2, '0');
          else if (kalan === 1) metin += String(oku(4));
        } else {
          break;
        }
      }
    } catch (e) {
      return null;
    }
    return metin;
  }

  /* ---------------- Görüntü: ikilileştirme ---------------- */
  function griDizisi(veri, genislik, yukseklik) {
    const gri = new Uint8Array(genislik * yukseklik);
    const rgba = veri.data || veri;
    const dortKanalli = veri.data !== undefined && rgba.length >= genislik * yukseklik * 4;
    for (let i = 0; i < gri.length; i++) {
      if (dortKanalli) {
        const j = i * 4;
        // Parlaklık (insan gözü ağırlıkları): 0.299 R + 0.587 G + 0.114 B
        gri[i] = (rgba[j] * 77 + rgba[j + 1] * 150 + rgba[j + 2] * 29) >> 8;
      } else {
        gri[i] = rgba[i];
      }
    }
    return gri;
  }

  // 8x8 blok eşiği: yerel ortalama; düz blokta komşu eşiği, o da yoksa min/2.
  function ikililestir(gri, genislik, yukseklik) {
    const ikili = new Uint8Array(genislik * yukseklik);
    const blok = 8;
    const blokG = Math.ceil(genislik / blok);
    const blokY = Math.ceil(yukseklik / blok);
    const esikler = new Float32Array(blokG * blokY);

    for (let by = 0; by < blokY; by++) {
      for (let bx = 0; bx < blokG; bx++) {
        let enAz = 255;
        let enCok = 0;
        let toplam = 0;
        let sayi = 0;
        const yBitis = Math.min((by + 1) * blok, yukseklik);
        const xBitis = Math.min((bx + 1) * blok, genislik);
        for (let y = by * blok; y < yBitis; y++) {
          for (let x = bx * blok; x < xBitis; x++) {
            const v = gri[y * genislik + x];
            if (v < enAz) enAz = v;
            if (v > enCok) enCok = v;
            toplam += v;
            sayi++;
          }
        }
        let esik;
        if (enCok - enAz > 24) {
          esik = sayi ? toplam / sayi : 0;
        } else {
          // Düz blok: min/2 güvenli varsayılan; komşu eşiği daha koyuysa
          // (gerçek bir desenin kenarıysa) onu kullan.
          esik = enAz / 2;
          if (bx > 0 && by > 0) {
            const komsu = (esikler[by * blokG + bx - 1] +
              2 * esikler[(by - 1) * blokG + bx] +
              esikler[(by - 1) * blokG + bx - 1]) / 4;
            if (enAz < komsu) esik = komsu;
          }
        }
        esikler[by * blokG + bx] = esik;
        for (let y = by * blok; y < yBitis; y++) {
          for (let x = bx * blok; x < xBitis; x++) {
            ikili[y * genislik + x] = gri[y * genislik + x] <= esik ? 1 : 0;
          }
        }
      }
    }
    return ikili;
  }

  /* ---------------- Görüntü: bulucu desen ---------------- */
  // Bir doğru boyunca 1:1:3:1:1 oranını arar; merkez ve modül ölçüsü döner.
  function desenKontrol(ikili, genislik, yukseklik, x, y, dx, dy) {
    const sayac = [0, 0, 0, 0, 0];
    let px = x;
    let py = y;
    // Merkezdeki siyah (3 modül) önce sayılır.
    while (px >= 0 && py >= 0 && px < genislik && py < yukseklik && ikili[py * genislik + px]) {
      sayac[2]++; px -= dx; py -= dy;
    }
    while (px >= 0 && py >= 0 && px < genislik && py < yukseklik && !ikili[py * genislik + px]) {
      sayac[1]++; px -= dx; py -= dy;
    }
    while (px >= 0 && py >= 0 && px < genislik && py < yukseklik && ikili[py * genislik + px]) {
      sayac[0]++; px -= dx; py -= dy;
    }
    const merkezBas = { x: px + dx, y: py + dy };
    px = x + dx; py = y + dy;
    while (px >= 0 && py >= 0 && px < genislik && py < yukseklik && ikili[py * genislik + px]) {
      sayac[2]++; px += dx; py += dy;
    }
    while (px >= 0 && py >= 0 && px < genislik && py < yukseklik && !ikili[py * genislik + px]) {
      sayac[3]++; px += dx; py += dy;
    }
    while (px >= 0 && py >= 0 && px < genislik && py < yukseklik && ikili[py * genislik + px]) {
      sayac[4]++; px += dx; py += dy;
    }
    const merkezSon = { x: px - dx, y: py - dy };

    if (sayac.some(v => v === 0)) return null;
    const toplam = sayac.reduce((a, b) => a + b, 0);
    const modul = toplam / 7;
    const pay = modul * 0.7;
    if (Math.abs(sayac[0] - modul) > pay || Math.abs(sayac[1] - modul) > pay ||
        Math.abs(sayac[2] - 3 * modul) > 3 * pay || Math.abs(sayac[3] - modul) > pay ||
        Math.abs(sayac[4] - modul) > pay) {
      return null;
    }
    return {
      x: (merkezBas.x + merkezSon.x) / 2,
      y: (merkezBas.y + merkezSon.y) / 2,
      modul
    };
  }

  function buluculariBul(ikili, genislik, yukseklik) {
    const kumeler = []; // {x, y, modul, sayi}
    for (let y = 0; y < yukseklik; y++) {
      let kosuRenk = -1;
      const kosular = []; // {renk, uzunluk, bitisX}
      for (let x = 0; x < genislik; x++) {
        const renk = ikili[y * genislik + x];
        if (renk !== kosuRenk) {
          kosular.push({ renk, uzunluk: 1 });
          kosuRenk = renk;
        } else {
          kosular[kosular.length - 1].uzunluk++;
        }
        if (kosular.length > 5) kosular.shift();
        if (kosular.length === 5 && kosular[0].renk === 1 && kosular[4].renk === 1) {
          const [a, b, c, d, e] = kosular.map(k => k.uzunluk);
          const toplam = a + b + c + d + e;
          const modul = toplam / 7;
          const pay = modul * 0.7;
          if (Math.abs(a - modul) <= pay && Math.abs(b - modul) <= pay &&
              Math.abs(c - 3 * modul) <= 3 * pay && Math.abs(d - modul) <= pay &&
              Math.abs(e - modul) <= pay) {
            const merkezX = x - kosular[4].uzunluk - kosular[3].uzunluk - kosular[2].uzunluk / 2;
            const dikey = desenKontrol(ikili, genislik, yukseklik,
              Math.round(merkezX), y, 0, 1);
            if (dikey) {
              const yatay = desenKontrol(ikili, genislik, yukseklik,
                Math.round(dikey.x), Math.round(dikey.y), 1, 0);
              if (yatay) {
                const aday = {
                  x: yatay.x,
                  y: dikey.y,
                  modul: (modul + dikey.modul + yatay.modul) / 3,
                  sayi: 1
                };
                let yakin = null;
                for (const k of kumeler) {
                  const sinir = Math.max(3, Math.max(k.modul, aday.modul));
                  if (Math.abs(k.x - aday.x) <= sinir && Math.abs(k.y - aday.y) <= sinir) {
                    yakin = k;
                    break;
                  }
                }
                if (yakin) {
                  yakin.x = (yakin.x * yakin.sayi + aday.x) / (yakin.sayi + 1);
                  yakin.y = (yakin.y * yakin.sayi + aday.y) / (yakin.sayi + 1);
                  yakin.modul = (yakin.modul * yakin.sayi + aday.modul) / (yakin.sayi + 1);
                  yakin.sayi++;
                } else {
                  kumeler.push(aday);
                }
              }
            }
          }
        }
      }
    }
    return kumeler.filter(k => k.sayi >= 2);
  }

  /* ---------------- Görüntü: homografi ---------------- */
  function homografi(esleme) {
    const A = [];
    for (const p of esleme) {
      A.push([p.u, p.v, 1, 0, 0, 0, -p.u * p.x, -p.v * p.x, p.x]);
      A.push([0, 0, 0, p.u, p.v, 1, -p.u * p.y, -p.v * p.y, p.y]);
    }
    for (let i = 0; i < 8; i++) {
      let pivot = i;
      for (let r = i + 1; r < 8; r++) {
        if (Math.abs(A[r][i]) > Math.abs(A[pivot][i])) pivot = r;
      }
      if (Math.abs(A[pivot][i]) < 1e-9) return null;
      [A[i], A[pivot]] = [A[pivot], A[i]];
      const bolen = A[i][i];
      for (let c = i; c < 9; c++) A[i][c] /= bolen;
      for (let r = 0; r < 8; r++) {
        if (r === i) continue;
        const kat = A[r][i];
        if (!kat) continue;
        for (let c = i; c < 9; c++) A[r][c] -= kat * A[i][c];
      }
    }
    return A.map(s => s[8]);
  }

  function donusum(h, u, v) {
    const w = h[6] * u + h[7] * v + 1;
    return { x: (h[0] * u + h[1] * v + h[2]) / w, y: (h[3] * u + h[4] * v + h[5]) / w };
  }

  // Hizalama deseni (5x5: siyah çerçeve, beyaz halka, siyah merkez) arar.
  // Bulucu oranı (1:1:3:1:1) buraya uymaz; şablon doğrudan örneklenir.
  function hizalamaBul(ikili, genislik, yukseklik, beklenenX, beklenenY, modul) {
    const yaricap = Math.max(4, Math.round(modul * 5));
    const beklenen = (dx, dy) =>
      (Math.max(Math.abs(dx), Math.abs(dy)) === 2 || (dx === 0 && dy === 0)) ? 1 : 0;
    let enIyi = null;
    let enIyiPuan = -1;
    let enIyiUzaklik = Infinity;
    const xBas = Math.max(2, Math.floor(beklenenX) - yaricap);
    const xSon = Math.min(genislik - 3, Math.ceil(beklenenX) + yaricap);
    const yBas = Math.max(2, Math.floor(beklenenY) - yaricap);
    const ySon = Math.min(yukseklik - 3, Math.ceil(beklenenY) + yaricap);
    for (let y = yBas; y <= ySon; y++) {
      for (let x = xBas; x <= xSon; x++) {
        if (!ikili[y * genislik + x]) continue; // merkez siyah olmalı
        let puan = 0;
        for (let dy = -2; dy <= 2 && puan >= 0; dy++) {
          for (let dx = -2; dx <= 2; dx++) {
            const px = Math.round(x + dx * modul);
            const py = Math.round(y + dy * modul);
            const v = (px < 0 || py < 0 || px >= genislik || py >= yukseklik)
              ? 0 : ikili[py * genislik + px];
            if (v === beklenen(dx, dy)) puan++;
          }
        }
        if (puan < enIyiPuan) continue;
        const uzaklik = Math.hypot(x - beklenenX, y - beklenenY);
        if (puan > enIyiPuan || uzaklik < enIyiUzaklik) {
          enIyiPuan = puan;
          enIyiUzaklik = uzaklik;
          enIyi = { x, y };
        }
      }
    }
    // 25 örnekten en az 23'ü tutmalı ve beklenen yerden çok uzak olmamalı.
    if (enIyiPuan >= 23 && enIyiUzaklik <= modul * 6) return enIyi;
    return null;
  }

  function ucgenSec(kumeler) {
    let enIyi = null;
    let enIyiPuan = Infinity;
    for (let i = 0; i < kumeler.length; i++) {
      for (let j = i + 1; j < kumeler.length; j++) {
        for (let k = j + 1; k < kumeler.length; k++) {
          const uc = [kumeler[i], kumeler[j], kumeler[k]];
          for (let c = 0; c < 3; c++) {
            const m = uc[c];
            const a = uc[(c + 1) % 3];
            const b = uc[(c + 2) % 3];
            const v1 = { x: a.x - m.x, y: a.y - m.y };
            const v2 = { x: b.x - m.x, y: b.y - m.y };
            const l1 = Math.hypot(v1.x, v1.y);
            const l2 = Math.hypot(v2.x, v2.y);
            if (l1 < 10 || l2 < 10) continue;
            const cos = Math.abs((v1.x * v2.x + v1.y * v2.y) / (l1 * l2));
            if (cos > 0.35) continue;
            const oran = Math.abs(Math.log(l1 / l2));
            // Sürüm tutarlılığı: iki kenar da aynı ızgara boyunu vermeli.
            const modul = (m.modul + a.modul + b.modul) / 3;
            const tahmin = Math.round(((l1 + l2) / 2) / modul) + 7;
            const surum = Math.round((tahmin - 17) / 4);
            if (surum < 1 || surum > 10) continue;
            const boy = 17 + 4 * surum;
            if (Math.abs(tahmin - boy) > 4) continue;
            const uyum = Math.abs(l1 / (boy - 7) - modul) / modul
              + Math.abs(l2 / (boy - 7) - modul) / modul;
            const puan = cos * 2 + oran + uyum * 2;
            if (puan < enIyiPuan) {
              // Yön: görüntü koordinatlarında (y aşağı) TL köşesinde
              // TR'ye vektör ile BL'ye vektörün çaprazı pozitiftir.
              const capraz = v1.x * v2.y - v1.y * v2.x;
              const tr = capraz > 0 ? a : b;
              const bl = capraz > 0 ? b : a;
              enIyiPuan = puan;
              enIyi = { tl: m, tr, bl };
            }
          }
        }
      }
    }
    return enIyi;
  }

  function ornekle(ikili, genislik, yukseklik, h, boy) {
    // Yerel modül ölçüsü: küçük modülde 3x3 pencere komşu modüle taşar.
    const p0 = donusum(h, 0.5, 0.5);
    const px1 = donusum(h, 1.5, 0.5);
    const py1 = donusum(h, 0.5, 1.5);
    const yerelModul = (Math.hypot(px1.x - p0.x, px1.y - p0.y)
      + Math.hypot(py1.x - p0.x, py1.y - p0.y)) / 2;
    const yaricap = yerelModul >= 3 ? 1 : 0;

    const matris = [];
    for (let y = 0; y < boy; y++) {
      const satir = [];
      for (let x = 0; x < boy; x++) {
        const p = donusum(h, x + 0.5, y + 0.5);
        const px = Math.round(p.x);
        const py = Math.round(p.y);
        if (px < 0 || py < 0 || px >= genislik || py >= yukseklik) return null;
        let koyu = 0;
        let sayi = 0;
        for (let dy = -yaricap; dy <= yaricap; dy++) {
          for (let dx = -yaricap; dx <= yaricap; dx++) {
            const qx = px + dx;
            const qy = py + dy;
            if (qx < 0 || qy < 0 || qx >= genislik || qy >= yukseklik) continue;
            koyu += ikili[qy * genislik + qx];
            sayi++;
          }
        }
        satir.push(koyu * 2 >= sayi ? 1 : 0);
      }
      matris.push(satir);
    }
    return matris;
  }

  function goruntuVerisiCoz(veri) {
    const genislik = veri.width || veri.genislik;
    const yukseklik = veri.height || veri.yukseklik;
    if (!genislik || !yukseklik) return null;

    const gri = griDizisi(veri, genislik, yukseklik);
    const ikili = ikililestir(gri, genislik, yukseklik);
    const kumeler = buluculariBul(ikili, genislik, yukseklik);
    if (kumeler.length < 3) return null;

    const ucgen = ucgenSec(kumeler);
    if (!ucgen) return null;
    const { tl, tr, bl } = ucgen;

    // Modül ölçüsü ve sürüm tahmini: bulucu merkezleri arası (boy - 7) modüldür.
    const modul = (tl.modul + tr.modul + bl.modul) / 3;
    const d1 = Math.hypot(tr.x - tl.x, tr.y - tl.y);
    const d2 = Math.hypot(bl.x - tl.x, bl.y - tl.y);
    let tahmin = Math.round(((d1 + d2) / 2) / modul) + 7;
    let surum = Math.round((tahmin - 17) / 4);
    surum = Math.max(1, Math.min(10, surum));
    const boy = 17 + 4 * surum;

    // Dördüncü köşe: paralelkenar; hizalama bulunursa gerçek nokta.
    let dorduncu = { x: tr.x + bl.x - tl.x, y: tr.y + bl.y - tl.y };
    let dorduncuModul = { u: boy - 3.5, v: boy - 3.5 };
    let hizali = null;
    if (surum >= 2) {
      const merkez = boy - 6.5;
      const oran = (merkez - 3.5) / (boy - 7);
      const beklenenX = tl.x + (tr.x - tl.x) * oran + (bl.x - tl.x) * oran;
      const beklenenY = tl.y + (tr.y - tl.y) * oran + (bl.y - tl.y) * oran;
      hizali = hizalamaBul(ikili, genislik, yukseklik, beklenenX, beklenenY, modul);
      if (hizali) {
        dorduncu = hizali;
        dorduncuModul = { u: merkez, v: merkez };
      }
    }

    const h = homografi([
      { u: 3.5, v: 3.5, x: tl.x, y: tl.y },
      { u: boy - 3.5, v: 3.5, x: tr.x, y: tr.y },
      { u: 3.5, v: boy - 3.5, x: bl.x, y: bl.y },
      { u: dorduncuModul.u, v: dorduncuModul.v, x: dorduncu.x, y: dorduncu.y }
    ]);
    if (!h) return null;

    const matris = ornekle(ikili, genislik, yukseklik, h, boy);
    if (!matris) return null;
    return matrisCoz(matris) ?? matrisCoz(matris[0].map((_, i) => matris.map(s => s[i])));
  }

  return { matrisCoz, goruntuVerisiCoz };
})();

if (typeof module !== 'undefined' && module.exports) module.exports = QrOku;
