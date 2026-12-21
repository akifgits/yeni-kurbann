'use strict';
/* ============================================================
   DÖNEM YÖNETİMİ
   ============================================================ */
Gorunum.donem = async function (hedef) {
  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Dönem Yönetimi', yukleniyorKutu(),
      '<button class="dugme birincil" id="dn-yeni">+ Yeni Dönem</button>');
    try {
      const sonuc = await Api.get('/donemler');
      const items = sonuc.items || [];

      hedef.innerHTML = sayfaKabuk('Dönem Yönetimi', `
        <div class="kart">
          <div class="kart-baslik">Dönemler</div>
          <div class="tablo-sarmal"><table class="tablo"><thead><tr>
            <th>Yıl</th><th>Ad</th><th>Durum</th>
            <th class="sag">Hayvan</th><th class="sag">Hisse</th><th>Başlangıç</th><th>Kapanış</th>
          </tr></thead><tbody>
          ${items.map(d => `<tr>
            <td><strong>${d.year}</strong></td>
            <td>${e(d.name)}</td>
            <td>${Number(d.is_active) === 1
              ? '<span class="rozet yesil">AKTİF</span>'
              : '<span class="rozet turuncu">Geçmiş</span>'}</td>
            <td class="sag">${d.kurban_sayisi || 0}</td>
            <td class="sag">${d.hisse_sayisi || 0}</td>
            <td class="soluk">${Bicim.tarih(d.started_at)}</td>
            <td class="soluk">${d.closed_at ? Bicim.tarih(d.closed_at) : '—'}</td>
          </tr>`).join('')}
          </tbody></table></div>
        </div>
        <div class="uyari-cubuk">
          Yeni dönem açıldığında önceki dönem <strong>salt okunur</strong> olur: bölgeler, müşteriler ve
          kullanıcılar korunur; hayvan, hisse, ödeme, kesim ve dağıtım kayıtları sıfırdan başlar.
        </div>`,
        '<button class="dugme birincil" id="dn-yeni">+ Yeni Dönem</button>');

      hedef.querySelector('#dn-yeni').addEventListener('click', () => donemFormu(ciz));
    } catch (hata) {
      hedef.innerHTML = sayfaKabuk('Dönem Yönetimi', bosKutu(hata.message));
    }
  }

  await ciz();
};

function donemFormu(yenile) {
  const yil = new Date().getFullYear() + 1;
  const arka = Modal.ac('Yeni Dönem', `
    <form id="dn-form">
      <div class="form-izgara">
        <div class="alan"><label>Yıl <span class="zorunlu">*</span></label>
          <input name="year" type="number" value="${yil}" min="2000" max="2100" required></div>
        <div class="alan tam"><label>Dönem adı <span class="zorunlu">*</span></label>
          <input name="name" value="${yil} Kurban Bayramı" required></div>
      </div>
      <div class="uyari-cubuk" style="margin-top:16px;margin-bottom:0">
        Mevcut aktif dönem pasifleşecek ve <strong>salt okunur</strong> olacak. Bu işlem geri alınamaz.
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="dn-kaydet">Dönemi Aç</button>`);

  arka.querySelector('#dn-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#dn-form');
    try {
      await Api.post('/donemler', {
        year: Number(f.year.value),
        name: f.name.value.trim()
      });
      Modal.kapat();
      bildir('Yeni dönem açıldı.', null);
      if (typeof Uygulama !== 'undefined') await Uygulama.donemYukle();
      if (yenile) yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}
