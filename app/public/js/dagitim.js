/* ============================================================
   ÇATI Kurban — ekran 7: Et dağıtımı
   Bağımlılık: core.js, views.js
   ============================================================ */
'use strict';

Gorunum.dagitim = async function (hedef) {
  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Et Dağıtımı', `
      <div id="d-liste">${yukleniyorKutu()}</div>`);
    await listele();
  }

  async function listele() {
    const kutu = hedef.querySelector('#d-liste');
    if (!kutu) return;
    kutu.innerHTML = yukleniyorKutu();
    try {
      const sonuc = await Api.get('/dagitim', { boy: 200 });
      const items = sonuc.items || [];
      const sayilar = (sonuc.ozet && sonuc.ozet.asama_sayilari) || {};
      const bekleyenler = items.filter(h => h.stage !== 'TeslimEdildi');
      const teslimEdilenler = items.filter(h => h.stage === 'TeslimEdildi');
      const YONTEM = { Elden: 'Elden Teslim', Kargo: 'Kargo ile Teslim', Surucu: 'Sürücü ile Teslim', Diger: 'Diğer Teslim' };
      const IKON = { Kesimhane: '✂', Parcalama: '⬚', Paketleme: '⬔', KesimhanedenTeslim: '⇥', DagitimBolgesineVerildi: '◎', SurucuAldi: '▸', TeslimEdildi: '✓' };

      if (!items.length) {
        kutu.innerHTML = '<div class="bos-durum">Dağıtılacak hisse yok.</div>';
        return;
      }

      const kutular = ASAMALAR.map(([kod, ad]) => {
        const n = sayilar[kod] || 0;
        return `<div class="asama-kutu${n > 0 ? ' aktif' : ''}"><div class="asama-kutu-ust"><span aria-hidden="true">${IKON[kod] || ''}</span><strong>${n}</strong></div><div class="asama-kutu-ad">${e(ad)}</div></div>`;
      }).join('<span class="asama-ok" aria-hidden="true">→</span>');

      const bekleyenSatir = bekleyenler.map(h => `<tr>
          <td class="mono"><strong>${e(h.tag_no)}</strong><div class="soluk kucuk-yazi">${h.share_no}. hisse</div></td>
          <td><strong>${e(h.musteri)}</strong></td>
          <td><span class="rozet yesil">${e(h.bolge || '—')}</span></td>
          <td><select data-asama-sec="${e(h.id)}" aria-label="Aşama seç">
            ${ASAMALAR.filter(a => a[0] !== 'TeslimEdildi').map(([k, ad]) => `<option value="${k}"${k === h.stage ? ' selected' : ''}>${e(ad)}</option>`).join('')}
          </select></td>
          <td class="sag"><button class="dugme kucuk" data-teslim="${e(h.id)}" data-musteri="${e(h.musteri || '')}">Teslim Et</button></td>
        </tr>`).join('');

      const teslimSatir = teslimEdilenler.map(h => `<tr>
          <td><strong>${e(h.teslim_alan || h.musteri || '—')}</strong></td>
          <td>${h.delivered_at ? Bicim.tarihSaat(h.delivered_at) : '—'}</td>
          <td>${e(YONTEM[h.teslim_yontemi] || h.teslim_yontemi || '—')}</td>
          <td><span class="rozet yesil">✓ Teslim Edildi</span></td>
        </tr>`).join('');

      kutu.innerHTML = `
        <p class="soluk" style="margin:2px 0 14px">${bekleyenler.length} teslimat bekliyor · ${teslimEdilenler.length} teslim edildi</p>
        <div class="asama-kutular">${kutular}</div>
        <h3 class="dagitim-baslik">Teslim Bekleyenler</h3>
        <div class="kart"><div class="tablo-sarmal">${bekleyenler.length
          ? `<table class="tablo"><thead><tr><th>Hayvan</th><th>Hissedar</th><th>Bölge</th><th>Aşama</th><th class="sag">İşlem</th></tr></thead><tbody>${bekleyenSatir}</tbody></table>`
          : '<div class="bos-durum">Bekleyen teslimat yok.</div>'}</div></div>
        <h3 class="dagitim-baslik">Teslim Edilenler</h3>
        <div class="kart"><div class="tablo-sarmal">${teslimEdilenler.length
          ? `<table class="tablo"><thead><tr><th>Teslim Alan</th><th>Tarih</th><th>Şekil</th><th>Durum</th></tr></thead><tbody>${teslimSatir}</tbody></table>`
          : '<div class="bos-durum">Henüz teslim edilen yok.</div>'}</div></div>`;

      kutu.querySelectorAll('[data-asama-sec]').forEach(sel => {
        sel.addEventListener('change', async () => {
          const id = sel.dataset.asamaSec;
          sel.disabled = true;
          try {
            await Api.post('/dagitim/' + id + '/asama', { asama: sel.value });
            bildir('Aşama güncellendi.');
            await listele();
          } catch (hata) {
            bildir(hata.message, 'hata');
            sel.disabled = false;
          }
        });
      });
      kutu.querySelectorAll('[data-teslim]').forEach(b => {
        b.addEventListener('click', () => teslimFormu(b.dataset.teslim, b.dataset.musteri, listele));
      });
    } catch (hata) {
      kutu.innerHTML = `<div class="bos-durum uyari-metin">${e(hata.message)}</div>`;
    }
  }

  await ciz();
};

function asamaSec(hisseId, yenile) {
  const arka = Modal.ac('Aşamayı İlerlet', `
    <p class="soluk" style="margin-top:0">Aşama yalnız ileri alınabilir; geri alınamaz.</p>
    <div class="form-izgara">
      <div class="alan tam"><label>Yeni aşama</label>
        <select id="as-secim">
          ${ASAMALAR.filter(a => a[0] !== 'TeslimEdildi')
            .map(([k, ad]) => `<option value="${k}">${ad}</option>`).join('')}
        </select></div>
    </div>
    <p class="ipucu" style="margin-top:12px">Son aşama (Teslim Edildi) için "Teslim Et" düğmesini kullanın.</p>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="as-kaydet">Kaydet</button>`);

  arka.querySelector('#as-kaydet').addEventListener('click', async () => {
    const secim = arka.querySelector('#as-secim').value;
    try {
      await Api.post('/dagitim/' + hisseId + '/asama', { asama: secim });
      Modal.kapat();
      bildir('Aşama güncellendi.', null);
      if (yenile) yenile();
    } catch (hata) { bildir(hata.message, 'hata'); }
  });
}

function teslimFormu(hisseId, musteri, yenile) {
  const arka = Modal.ac('Teslim Et', `
    <form id="t-form">
      <div class="form-izgara">
        <div class="alan tam"><label>Teslim alan kişinin adı <span class="zorunlu">*</span></label>
          <input name="recipient" value="${e(musteri || '')}" required></div>
        <div class="alan"><label>Yöntem</label>
          <select name="method">
            <option value="Elden">Elden</option>
            <option value="Kargo">Kargo</option>
            <option value="Surucu">Sürücü</option>
            <option value="Diger">Diğer</option>
          </select></div>
        <div class="alan tam"><label>Not</label><input name="note"></div>
      </div>
      <p class="ipucu" style="margin-top:12px">
        Teslim kaydı geri alınamaz ve hisse "Teslim Edildi" olarak kapanır.
      </p>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="t-kaydet">Teslim Et</button>`);

  arka.querySelector('#t-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#t-form');
    try {
      await Api.post('/dagitim/' + hisseId + '/teslim', {
        recipient: f.recipient.value.trim(),
        method: f.method.value,
        note: f.note.value.trim()
      });
      Modal.kapat();
      bildir('Teslim kaydedildi.', null);
      if (yenile) yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}
