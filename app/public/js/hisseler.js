/* ============================================================
   ÇATI Kurban — ekran 4: Hisseler + hisse QR etiketi
   Bağımlılık: core.js, views.js
   ============================================================ */
'use strict';

Gorunum.hisseler = async function (hedef) {
  let asamaFiltre = '';

  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Hisseler', `
      <div class="kart">
        <div class="arac-cubugu">
          <select id="hs-asama">
            <option value="">Tüm aşamalar</option>
            ${ASAMALAR.map(([k, ad]) => `<option value="${k}">${ad}</option>`).join('')}
          </select>
          <div class="sag"><span class="soluk kucuk-yazi" id="hs-adet"></span></div>
        </div>
        <div id="hs-liste">${yukleniyorKutu()}</div>
      </div>`);

    if (asamaFiltre) hedef.querySelector('#hs-asama').value = asamaFiltre;
    await listele();

    hedef.querySelector('#hs-asama').addEventListener('change', ev => {
      asamaFiltre = ev.target.value;
      listele();
    });
  }

  async function listele() {
    const kutu = hedef.querySelector('#hs-liste');
    if (!kutu) return;
    kutu.innerHTML = yukleniyorKutu();
    try {
      const sonuc = await Api.get('/dagitim', { asama: asamaFiltre, boy: 200 });
      const items = sonuc.items || [];
      const adet = hedef.querySelector('#hs-adet');
      if (adet) adet.textContent = (sonuc.meta ? sonuc.meta.toplam : items.length) + ' hisse';

      if (!items.length) {
        kutu.innerHTML = '<div class="bos-durum">Satılmış hisse yok.</div>';
        return;
      }

      kutu.innerHTML = `<div class="tablo-sarmal"><table class="tablo">
        <thead><tr>
          <th>Hayvan</th><th>Hisse</th><th>Müşteri</th><th>Bölge</th>
          <th class="sag">Fiyat</th><th>Ödeme</th><th>Aşama</th><th class="sag">İşlem</th>
        </tr></thead><tbody>
        ${items.map(h => `<tr>
          <td class="mono">${e(h.tag_no)}</td>
          <td>${h.share_no}</td>
          <td>${e(h.musteri || '—')}</td>
          <td>${e(h.bolge || '—')}</td>
          <td class="sag">${Bicim.para(h.price)}</td>
          <td>${odemeRozet(h.payment_status)}</td>
          <td>${asamaEtiket(h.stage)}</td>
          <td class="sag">
            <button class="dugme kucuk" data-qr="${e(h.id)}" title="QR kod ve link" aria-label="QR kod ve link">QR</button>
          </td>
        </tr>`).join('')}
        </tbody></table></div>`;

      kutu.querySelectorAll('[data-qr]').forEach(b => {
        b.addEventListener('click', () => etiketGoster(b.dataset.qr));
      });
    } catch (hata) {
      kutu.innerHTML = `<div class="bos-durum uyari-metin">${e(hata.message)}</div>`;
    }
  }

  await ciz();
};

/* Hisse QR etiketi: büyük QR + kopyalanabilir link (girişli) */
async function etiketGoster(hisseId) {
  const arka = Modal.ac('Hisse QR Etiketi', yukleniyorKutu());
  try {
    const { etiket: t } = await Api.get('/etiket/' + hisseId);
    const link = location.origin + '/?etiket=' + encodeURIComponent(hisseId);

    // QR'ı oturum jetonuyla çek (görsel isteği jeton taşıyamaz → fetch + blob).
    // PNG kullanılıyor: sunucu her modülü tam 16 px çiziyor, tarayıcı SVG
    // ölçeklerken modüller kesirli piksele düşüp okunmaz hale gelmiyor.
    let qrSrc = '';
    try {
      const yanit = await fetch(API_KOK + '/etiket/' + hisseId + '/qr.png', {
        headers: { 'Authorization': 'Bearer ' + Oturum.token() }
      });
      if (yanit.ok) {
        qrSrc = URL.createObjectURL(await yanit.blob());
      }
    } catch (e2) { /* QR alınamazsa link yine gösterilir */ }

    const harita = t.adres
      ? 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(t.adres)
      : '';

    arka.querySelector('.modal-govde').innerHTML = `
      <div class="qr-pencere">
        <div class="qr-baslik mono">${e(t.tag_no)} / ${t.hisse_no}. hisse</div>
        <div class="soluk" style="margin-bottom:4px">${e(t.tur)}</div>
        <div style="margin:10px 0 4px">${asamaSerit(t.asama)}</div>
        ${qrSrc
          ? `<img class="qr-gorsel" src="${qrSrc}" alt="Hisse QR kodu">`
          : '<div class="qr-yok">QR görseli yüklenemedi. Pencereyi kapatıp yeniden deneyin.</div>'}
        ${qrSrc
          ? '<button type="button" class="dugme kucuk" id="qr-buyut" style="margin:0 0 10px">QR\'ı büyüt</button>'
          : ''}
        <div class="qr-link-satir">
          <input id="qr-link" type="text" readonly value="${e(link)}" aria-label="Etiket bağlantısı">
          <button type="button" class="dugme birincil" id="qr-kopyala">Linki kopyala</button>
        </div>
        <p class="ipucu" style="margin:0 0 10px">
          Telefon kamerasıyla QR'ı okutun; bağlantı bu hissenin etiketini açar.
          Etiket dağıtım ekibi içindir.
        </p>
        ${harita
          ? `<a class="dugme kucuk" id="qr-harita" href="${e(harita)}" target="_blank" rel="noopener" style="margin:0 0 12px">📍 Haritada Aç</a>`
          : ''}
        <div class="qr-bilgi">
          <span class="soluk">Kesimhane</span><strong>${e(t.kesimhane || '—')}</strong>
          <span class="soluk">Bölge</span><strong>${e(t.bolge || '—')}</strong>
          <span class="soluk">Alıcı</span><strong>${e(t.alici || '—')}</strong>
          <span class="soluk">Telefon</span><strong>${e(Bicim.telefon(t.telefon))}</strong>
          <span class="soluk">Adres</span><strong>${e(t.adres || '—')}</strong>
        </div>
      </div>`;

    arka.querySelector('#qr-kopyala').addEventListener('click', () => linkKopyala(link));
    const buyut = arka.querySelector('#qr-buyut');
    if (buyut) buyut.addEventListener('click', () => tamEkranQr(qrSrc));
  } catch (hata) {
    arka.querySelector('.modal-govde').innerHTML = `<p class="uyari-metin">${e(hata.message)}</p>`;
  }
}

/* QR'ı tam ekran göster: küçük ekranda/uzaktan okutmak için */
function tamEkranQr(kaynak) {
  const kat = document.createElement('div');
  kat.className = 'qr-tam';
  kat.innerHTML = `<img src="${kaynak}" alt="Hisse QR kodu (büyük)">
    <p class="qr-tam-ipucu">Kapatmak için dokunun veya Esc'e basın</p>`;
  const kapat = () => {
    document.removeEventListener('keydown', esc);
    kat.remove();
  };
  const esc = (o) => { if (o.key === 'Escape') kapat(); };
  kat.addEventListener('click', kapat);
  document.addEventListener('keydown', esc);
  document.body.appendChild(kat);
}

/* Panoya kopyala: güvenli bağlamda Clipboard API, değilse eski yöntem */
async function linkKopyala(metin) {
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(metin);
    } else {
      const alan = document.createElement('textarea');
      alan.value = metin;
      alan.setAttribute('readonly', '');
      alan.style.position = 'fixed';
      alan.style.top = '-1000px';
      document.body.appendChild(alan);
      alan.select();
      const tamam = document.execCommand('copy');
      alan.remove();
      if (!tamam) throw new Error('kopyalanamadı');
    }
    bildir('Bağlantı kopyalandı.');
  } catch (e2) {
    bildir('Bağlantı kopyalanamadı; yazıyı elle seçip kopyalayın.', 'uyari');
  }
}
