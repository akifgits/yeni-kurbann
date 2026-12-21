/* ============================================================
   ÇATI Kurban — ekranlar (11 modül)
   Her modül: render(hedef) + yardımcı işlemler.
   ============================================================ */
'use strict';

const Gorunum = {};

/* Ortak: sayfa başlığı + içerik kabuğu */
function sayfaKabuk(baslik, icerikHtml, sagDugmeler) {
  return `
    <div class="sayfa">
      <div class="sayfa-baslik">
        <h1>${e(baslik)}</h1>
        <div class="dugme-grup">${sagDugmeler || ''}</div>
      </div>
      ${icerikHtml}
    </div>`;
}

function yukleniyorKutu() {
  return '<div class="kart"><div class="yukleniyor">Yükleniyor…</div></div>';
}

function bosKutu(mesaj) {
  return `<div class="kart"><div class="bos-durum">${e(mesaj)}</div></div>`;
}

/* Rozet yardımcıları */
function odemeRozet(durum) {
  const m = { Bekliyor: 'kirmizi', Kismi: 'turuncu', Odendi: 'yesil' };
  const t = { Bekliyor: 'Bekliyor', Kismi: 'Kısmi', Odendi: 'Ödendi' };
  return `<span class="rozet ${m[durum] || 'gri'}">${t[durum] || e(durum)}</span>`;
}

function hisseDurumRozet(s) {
  if (!s || s.customer_id === null || s.customer_id === undefined) {
    return '<span class="rozet gri">Boş</span>';
  }
  return odemeRozet(s.payment_status);
}

const ASAMALAR = [
  ['Kesimhane', 'Kesimhane'],
  ['Parcalama', 'Parçalama'],
  ['Paketleme', 'Paketleme'],
  ['KesimhanedenTeslim', 'Kesimhaneden Teslim'],
  ['DagitimBolgesineVerildi', 'Dağıtıma Verildi'],
  ['SurucuAldi', 'Sürücü Aldı'],
  ['TeslimEdildi', 'Teslim Edildi']
];

function asamaSerit(mevcut) {
  const idx = ASAMALAR.findIndex(a => a[0] === mevcut);
  return '<div class="asama-serit">' + ASAMALAR.map(([k, ad], i) => {
    const sinif = i < idx ? 'tamam' : (i === idx ? 'simdi' : '');
    return `<div class="asama ${sinif}">${e(ad)}</div>`;
  }).join('') + '</div>';
}

