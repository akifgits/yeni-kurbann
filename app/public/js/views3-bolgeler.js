'use strict';
/* ============================================================
   9) BÖLGELER
   ============================================================ */
Gorunum.bolgeler = async function (hedef) {
  // Excel için bölge seçimi: yeniden çizimde seçim korunur.
  let bolgeler = [];
  let seciliBolge = '';

  // Masaüstü ve mobil aynı başlık düğmeleri: dar ekranda .sayfa-baslik sarar.
  // Bölge seçici + Excel düğmesi ikilisi, "+ Yeni Bölge"den önce gelir.
  const ustDugmeler = () =>
    '<label class="excel-etiket" for="excel-bolge">Excel bölgesi</label>' +
    '<select id="excel-bolge" class="bolge-secici">' +
      '<option value="">Tüm bölgeler</option>' +
      bolgeler.map(b => '<option value="' + e(b.id) + '"' +
        (b.id === seciliBolge ? ' selected' : '') + '>' + e(b.name) + '</option>').join('') +
    '</select>' +
    '<button type="button" class="dugme" id="b-excel">↓ Excel indir</button>' +
    '<button type="button" class="dugme birincil" id="b-yeni">+ Yeni Bölge</button>';

  // Başlığın altındaki küçük site QR'ı: dar ekranda metin alta sarar.
  const SITE_ADRESI = 'https://ckurban.liveblog365.com';
  const QR_KUTU =
    '<div class="qr-site-kutu">' +
      '<img id="qr-site" class="qr-site-gorsel" alt="Site QR kodu" width="88" height="88">' +
      '<div class="qr-site-yazi">' +
        '<div class="qr-site-adres">' + e(SITE_ADRESI) + '</div>' +
        '<div class="soluk kucuk-yazi">Telefonla okutunca site açılır.</div>' +
      '</div>' +
    '</div>';

  // QR görseli oturum jetonu ister → fetch + blob (görsel isteği jeton taşıyamaz).
  async function qrYukle() {
    const img = hedef.querySelector('#qr-site');
    if (!img) return;
    try {
      const yanit = await fetch(API_KOK + '/qr.png', {
        headers: { 'Authorization': 'Bearer ' + Oturum.token() }
      });
      if (!yanit.ok) return;
      const url = URL.createObjectURL(await yanit.blob());
      img.addEventListener('load', () => URL.revokeObjectURL(url), { once: true });
      img.src = url;
    } catch (e2) { /* QR alınamazsa adres ve açıklama yine görünür */ }
  }

  async function excelIndir() {
    const dugme = hedef.querySelector('#b-excel');
    if (!dugme || dugme.disabled) return;
    const secici = hedef.querySelector('#excel-bolge');
    const bolgeId = secici ? secici.value : '';
    const eskiMetin = dugme.textContent;
    dugme.disabled = true;
    dugme.textContent = 'İndiriliyor…';
    try {
      // Api.get JSON bekler; XLSX baytları için yedek ekranındaki fetch deseni izlenir.
      const yol = '/regions/excel' + (bolgeId ? '?region_id=' + encodeURIComponent(bolgeId) : '');
      const yanit = await fetch(API_KOK + yol, {
        headers: {
          'Authorization': 'Bearer ' + Oturum.token(),
          'Accept': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        }
      });
      if (!yanit.ok) {
        let mesaj = 'Excel indirilemedi.';
        try {
          const veri = await yanit.json();
          if (veri && veri.error) mesaj = veri.error;
        } catch (e2) { /* JSON değilse genel mesaj kalır */ }
        if (yanit.status === 401) {
          Oturum.temizle();
          if (typeof Uygulama !== 'undefined') Uygulama.girisEkrani();
        }
        throw new Error(mesaj);
      }
      const blob = await yanit.blob();
      const cd = yanit.headers.get('Content-Disposition') || '';
      const m = /filename="([^"]+)"/.exec(cd);
      const ad = m ? m[1] : 'bolgeler.xlsx';
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = ad;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(a.href);
      bildir('Excel indirildi.', null);
    } catch (hata) {
      bildir((hata && hata.message) || 'Excel indirilemedi.', 'hata');
    } finally {
      const d2 = hedef.querySelector('#b-excel');
      if (d2) { d2.disabled = false; d2.textContent = eskiMetin; }
    }
  }

  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Bölgeler', QR_KUTU + yukleniyorKutu(), ustDugmeler());
    try {
      const sonuc = await Api.get('/bolgeler');
      bolgeler = trSirala(sonuc.items || [], 'name');

      if (!bolgeler.length) {
        hedef.innerHTML = sayfaKabuk('Bölgeler', QR_KUTU + bosKutu('Henüz bölge yok.'), ustDugmeler());
      } else {
        hedef.innerHTML = sayfaKabuk('Bölgeler', QR_KUTU + `
          <div class="kpi-izgara">
            ${bolgeler.map(b => `
              <div class="kart" style="margin:0">
                <div class="kart-baslik">
                  ${e(b.name)}
                  <span class="sag">
                    <button class="dugme kucuk" data-duzenle="${e(b.id)}" data-ad="${e(b.name)}">Düzenle</button>
                  </span>
                </div>
                <div class="kart-govde">
                  <div class="soluk kucuk-yazi" style="margin-bottom:10px">
                    ${b.musteri_sayisi || 0} müşteri
                  </div>
                  <div style="font-size:12px;font-weight:600;margin-bottom:6px">Sürücüler</div>
                  <div class="satir" style="margin-bottom:10px">
                    ${(b.suruculer || []).map(s => `
                      <span class="rozet gri">${e(s.name)}
                        <button style="border:0;background:none;cursor:pointer;padding:0 0 0 4px;color:#b42318"
                          data-surucu-sil="${e(s.id)}" data-bolge="${e(b.id)}" aria-label="Sil">✕</button>
                      </span>`).join('') || '<span class="soluk kucuk-yazi">Sürücü yok</span>'}
                  </div>
                  <button class="dugme kucuk" data-surucu-ekle="${e(b.id)}">+ Sürücü</button>
                </div>
              </div>`).join('')}
          </div>`,
          ustDugmeler());
      }

      qrYukle();

      const secici = hedef.querySelector('#excel-bolge');
      if (secici) {
        secici.addEventListener('change', () => { seciliBolge = secici.value; });
      }
      const yeniDugme = hedef.querySelector('#b-yeni');
      if (yeniDugme) yeniDugme.addEventListener('click', () => bolgeFormu(null, ciz));
      const excelDugme = hedef.querySelector('#b-excel');
      if (excelDugme) excelDugme.addEventListener('click', excelIndir);

      hedef.querySelectorAll('[data-duzenle]').forEach(b => {
        b.addEventListener('click', () => bolgeFormu(b.dataset.duzenle, ciz, b.dataset.ad));
      });

      hedef.querySelectorAll('[data-surucu-ekle]').forEach(b => {
        b.addEventListener('click', () => surucuFormu(b.dataset.surucuEkle, ciz));
      });

      hedef.querySelectorAll('[data-surucu-sil]').forEach(b => {
        b.addEventListener('click', async ev => {
          ev.preventDefault();
          try {
            await Api.del('/bolgeler/' + b.dataset.bolge + '/suruculer/' + b.dataset.surucuSil);
            bildir('Sürücü silindi.', null);
            ciz();
          } catch (hata) { bildir(hata.message, 'hata'); }
        });
      });
    } catch (hata) {
      hedef.innerHTML = sayfaKabuk('Bölgeler', QR_KUTU + bosKutu(hata.message));
      qrYukle();
    }
  }

  await ciz();
};

function bolgeFormu(id, yenile, mevcutAd) {
  const arka = Modal.ac(id ? 'Bölgeyi Düzenle' : 'Yeni Bölge', `
    <form id="b-form">
      <div class="form-izgara">
        <div class="alan tam"><label>Bölge adı <span class="zorunlu">*</span></label>
          <input name="name" value="${e(mevcutAd || '')}" required>
          <span class="ipucu">İlk harfler otomatik büyütülür; Türkçe karakterler korunur.</span></div>
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="b-kaydet">Kaydet</button>`);

  arka.querySelector('#b-kaydet').addEventListener('click', async () => {
    const ad = arka.querySelector('[name="name"]').value.trim();
    try {
      if (id) await Api.put('/bolgeler/' + id, { name: ad });
      else await Api.post('/bolgeler', { name: ad });
      Modal.kapat();
      bildir('Bölge kaydedildi.', null);
      if (yenile) yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}

function surucuFormu(bolgeId, yenile) {
  const arka = Modal.ac('Sürücü Ekle', `
    <form id="s-form">
      <div class="form-izgara">
        <div class="alan"><label>Ad Soyad <span class="zorunlu">*</span></label>
          <input name="name" required></div>
        <div class="alan"><label>Telefon</label>
          <input name="phone" placeholder="0555 111 22 33"></div>
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="s-kaydet">Ekle</button>`);

  arka.querySelector('#s-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#s-form');
    try {
      await Api.post('/bolgeler/' + bolgeId + '/suruculer', {
        name: f.name.value.trim(), phone: f.phone.value.trim()
      });
      Modal.kapat();
      bildir('Sürücü eklendi.', null);
      if (yenile) yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}
