/* ÇATI Kurban — hizmet işçisi (service worker).
   En küçük ve güvenli biçim: hiçbir şey önbelleğe alınmaz,
   her istek ağdan geçer. Güncelleme çubuğu, bekleyen yeni
   sürümde SKIP_WAITING iletisini gönderince bu sürüm devreye alır. */
self.addEventListener('activate', (olay) => {
  olay.waitUntil(self.clients.claim());
});
self.addEventListener('message', (olay) => {
  if (olay.data && olay.data.type === 'SKIP_WAITING') self.skipWaiting();
});
self.addEventListener('fetch', (olay) => {
  olay.respondWith(fetch(olay.request));
});
