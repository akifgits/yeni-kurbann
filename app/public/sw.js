/* ============================================================
   ÇATI Kurban — Service Worker (PWA kabuğu)
   Kural: /api/ asla önbelleğe alınmaz; qr.png/yazdir cache dışı.
   Güncelleme: install'da skipWaiting + SKIP_WAITING mesajı;
   statik dosyalar ağ öncelikli (network-first), önbellek yedeği.
   ============================================================ */
'use strict';

const CACHE_ADI = 'cati-shell-v20261222b';
const KABUK = [
  './index.html',
  './mobil.html',
  './css/app.css',
  './js/core.js',
  './js/views-ortak.js',
  './js/views-panel.js',
  './js/views-musteri.js',
  './js/views-hayvan.js',
  './js/hisseler.js',
  './js/odemeler.js',
  './js/kesim.js',
  './js/dagitim.js',
  './js/views3-muhasebe.js',
  './js/views3-bolgeler.js',
  './js/views3-raporlar.js',
  './js/views3-kullanicilar.js',
  './js/views3-donem.js',
  './js/views3-yapilacaklar.js',
  './js/views3-yedek.js',
  './js/qr-oku.js',
  './js/tara.js',
  './js/app.js',
  './js/mobil.js',
  './manifest.webmanifest',
  './icons/icon-192.png',
  './icons/icon-512.png',
  './icons/icon-maskable-512.png',
  './icons/logo.png'
];

self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_ADI).then(async cache => {
      // Tek dosya başarısız olsa bile kabuk kurulumu bozulmasın
      await Promise.allSettled(KABUK.map(yol => cache.add(yol)));
    })
  );
  // Yeni SW beklemeden devreye girsin; eski sayfa, mobil.js'deki
  // "Yeni sürümü yükle" düğmesiyle yenilenir (controllerchange).
  self.skipWaiting();
});

self.addEventListener('message', event => {
  if (event.data && event.data.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});

self.addEventListener('activate', event => {
  event.waitUntil((async () => {
    const adlar = await caches.keys();
    await Promise.all(adlar
      .filter(ad => ad.startsWith('cati-shell-') && ad !== CACHE_ADI)
      .map(ad => caches.delete(ad)));
    await self.clients.claim();
  })());
});

function cacheDisiMi(url) {
  return url.pathname.includes('/api/')
    || url.pathname.includes('/qr.png')
    || url.pathname.includes('/yazdir');
}

self.addEventListener('fetch', event => {
  const istek = event.request;
  if (istek.method !== 'GET') return;

  const url = new URL(istek.url);
  if (url.origin !== self.location.origin) return;

  // API ve QR/yazdır yolları her zaman ağdan (kimlik başlığı gerekir)
  if (cacheDisiMi(url)) {
    event.respondWith(fetch(istek));
    return;
  }

  // Sayfa gezinmeleri: önce ağ, olmazsa önbellekteki mobil/index
  const gezinme = istek.mode === 'navigate'
    || (istek.headers.get('accept') || '').includes('text/html');
  if (gezinme) {
    event.respondWith((async () => {
      try {
        // Gezinme yanıtı önbelleğe YAZILMAZ: açılış sınaması HTML'i
        // kabuk olarak saklanırsa eski kabuk kalıcılaşır.
        const yanit = await fetch(istek);
        return yanit;
      } catch (hata) {
        const hedef = url.pathname.endsWith('mobil.html') ? './mobil.html' : './index.html';
        const yedek = await caches.match(new URL(hedef, self.location.href), { ignoreSearch: true });
        if (yedek) return yedek;
        throw hata;
      }
    })());
    return;
  }

  // Statik js/css (ve ikon/manifest): ağ öncelikli (network-first).
  // Önce ağ; başarılı yanıt pathname anahtarıyla önbelleğe yazılır.
  // Ağ hatasında önbellek yedeği (sorgu yok sayılarak) döndürülür.
  const statik = /\.(js|css|webmanifest|png)$/i.test(url.pathname);
  if (statik) {
    event.respondWith((async () => {
      try {
        const yanit = await fetch(istek);
        if (yanit.ok) {
          const cache = await caches.open(CACHE_ADI);
          cache.put(new Request(url.origin + url.pathname), yanit.clone()).catch(() => {});
        }
        return yanit;
      } catch (hata) {
        const eslesme = await caches.match(istek, { ignoreSearch: true });
        if (eslesme) return eslesme;
        throw hata;
      }
    })());
    return;
  }

  // Diğer aynı köken GET'leri: ağ öncelikli
  event.respondWith(fetch(istek).catch(async () => {
    const eslesme = await caches.match(istek, { ignoreSearch: true });
    if (eslesme) return eslesme;
    throw new Error('Ağ ve önbellek yanıtı yok.');
  }));
});
