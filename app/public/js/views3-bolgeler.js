'use strict';
/* ============================================================
   9) BÖLGELER
   ============================================================ */
Gorunum.bolgeler = async function (hedef) {
  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Bölgeler', yukleniyorKutu(),
      '<button class="dugme birincil" id="b-yeni">+ Yeni Bölge</button>');
    try {
      const sonuc = await Api.get('/bolgeler');
      const items = trSirala(sonuc.items || [], 'name');

      if (!items.length) {
        hedef.innerHTML = sayfaKabuk('Bölgeler', bosKutu('Henüz bölge yok.'),
          '<button class="dugme birincil" id="b-yeni">+ Yeni Bölge</button>');
      } else {
        hedef.innerHTML = sayfaKabuk('Bölgeler', `
          <div class="kpi-izgara">
            ${items.map(b => `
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
          '<button class="dugme birincil" id="b-yeni">+ Yeni Bölge</button>');
      }

      hedef.querySelector('#b-yeni').addEventListener('click', () => bolgeFormu(null, ciz));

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
      hedef.innerHTML = sayfaKabuk('Bölgeler', bosKutu(hata.message));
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
