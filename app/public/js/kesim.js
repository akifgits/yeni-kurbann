/* ============================================================
   ÇATI Kurban — ekran 6: Kesim planlama
   Bağımlılık: core.js, views.js
   ============================================================ */
'use strict';

Gorunum.kesim = async function (hedef) {
  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Kesim Planlama', `
      <div class="kart">
        <div class="arac-cubugu">
          <div class="sag">
            <button class="dugme birincil" id="k-yeni">+ Yeni Plan</button>
          </div>
        </div>
        <div id="k-liste">${yukleniyorKutu()}</div>
      </div>`);

    await listele();

    hedef.querySelector('#k-yeni').addEventListener('click', () => kesimFormu(ciz));
  }

  async function listele() {
    const kutu = hedef.querySelector('#k-liste');
    if (!kutu) return;
    kutu.innerHTML = yukleniyorKutu();
    try {
      const sonuc = await Api.get('/kesim-planlari', { boy: 50 });
      const items = sonuc.items || [];
      if (!items.length) {
        kutu.innerHTML = '<div class="bos-durum">Kesim planı yok.</div>';
        return;
      }
      kutu.innerHTML = items.map(p => `
        <div class="kart" style="margin:16px">
          <div class="kart-baslik">
            ${Bicim.tarih(p.planned_date)} ${p.planned_time ? p.planned_time.slice(0, 5) : ''}
            — ${e(p.slaughterhouse)}
            <span class="rozet ${p.status === 'Tamamlandi' ? 'yesil' : p.status === 'Iptal' ? 'kirmizi' : 'turuncu'}">${e(p.status)}</span>
            <span class="sag">
              ${p.status === 'Planlandi' ? `
                <button class="dugme kucuk" data-duzelt="${e(p.id)}">Düzelt</button>
                <button class="dugme kucuk birincil" data-tamamla="${e(p.id)}">Tamamla</button>
                <button class="dugme kucuk tehlike" data-iptal="${e(p.id)}">İptal</button>` : ''}
            </span>
          </div>
          <div class="kart-govde">
            <div class="soluk kucuk-yazi" style="margin-bottom:8px">
              Personel: ${e(p.staff || '—')} · ${p.hayvan_sayisi || 0} hayvan
            </div>
            <div class="satir">
              ${(p.hayvanlar || []).map(h =>
                `<span class="rozet ${h.status === 'Kesildi' ? 'yesil' : 'gri'} mono">${e(h.tag_no)}</span>`
              ).join('') || '<span class="soluk">Hayvan atanmadı</span>'}
            </div>
          </div>
        </div>`).join('');

      kutu.querySelectorAll('[data-duzelt]').forEach(b => {
        b.addEventListener('click', () => {
          const plan = items.find(x => x.id === b.dataset.duzelt);
          if (plan) kesimFormu(ciz, plan);
        });
      });

      kutu.querySelectorAll('[data-tamamla]').forEach(b => {
        b.addEventListener('click', async () => {
          const ok = await Modal.onay('Kesimi Tamamla',
            'Plan tamamlanacak, hayvanlar "Kesildi" olacak ve satılmış hisseler "Parçalama" aşamasına geçecek.',
            'Tamamla');
          if (!ok) return;
          try {
            await Api.post('/kesim-planlari/' + b.dataset.tamamla + '/tamamla');
            bildir('Kesim tamamlandı.', null);
            listele();
          } catch (hata) { bildir(hata.message, 'hata'); }
        });
      });

      kutu.querySelectorAll('[data-iptal]').forEach(b => {
        b.addEventListener('click', async () => {
          const ok = await Modal.onay('Planı İptal Et', 'Bu kesim planı iptal edilecek.', 'İptal Et', true);
          if (!ok) return;
          try {
            await Api.post('/kesim-planlari/' + b.dataset.iptal + '/iptal');
            bildir('Plan iptal edildi.', null);
            listele();
          } catch (hata) { bildir(hata.message, 'hata'); }
        });
      });
    } catch (hata) {
      kutu.innerHTML = `<div class="bos-durum uyari-metin">${e(hata.message)}</div>`;
    }
  }

  await ciz();
};

async function kesimFormu(yenile, plan) {
  let hayvanlar = [];
  try { hayvanlar = (await Api.get('/hayvanlar', { boy: 300 })).items || []; } catch (e2) {}

  const secili = new Set(plan ? (plan.hayvanlar || []).map(h => h.id) : []);
  const tarih = plan ? String(plan.planned_date || '').slice(0, 10) : Bicim.bugun();
  const saat = plan && plan.planned_time ? String(plan.planned_time).slice(0, 5) : '';

  const liste = hayvanlar.map(h => `
    <label>
      <input type="checkbox" name="animal_ids" value="${e(h.id)}"${secili.has(h.id) ? ' checked' : ''}>
      <span class="mono">${e(h.tag_no)}</span>
      <span class="soluk">${h.type === 'BBAS' ? 'B.BAŞ' : 'K.BAŞ'}${h.status !== 'Bekliyor' ? ' · ' + e(h.status) : ''}</span>
    </label>`).join('');

  const arka = Modal.ac(plan ? 'Kesim Planını Düzelt' : 'Yeni Kesim Planı', `
    <form id="k-form">
      <div class="form-izgara">
        <div class="alan"><label>Tarih <span class="zorunlu">*</span></label>
          <input name="planned_date" type="date" value="${e(tarih)}" required></div>
        <div class="alan"><label>Saat</label><input name="planned_time" type="time" value="${e(saat)}"></div>
        <div class="alan"><label>Mezbaha <span class="zorunlu">*</span></label>
          <input name="slaughterhouse" required value="${e(plan ? plan.slaughterhouse || '' : '')}"></div>
        <div class="alan"><label>Personel</label><input name="staff" value="${e(plan ? plan.staff || '' : '')}"></div>
        <div class="alan tam"><label>Hayvanlar <span class="zorunlu">*</span></label>
          <div class="liste-kutu">${liste || '<div class="bos-durum">Hayvan yok</div>'}</div>
        </div>
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="k-kaydet">${plan ? 'Kaydet' : 'Planla'}</button>`);

  arka.querySelector('#k-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#k-form');
    const seciliHayvanlar = [...f.querySelectorAll('input[name="animal_ids"]:checked')].map(x => x.value);
    const govde = {
      planned_date: f.planned_date.value,
      planned_time: f.planned_time.value || null,
      slaughterhouse: f.slaughterhouse.value.trim(),
      staff: f.staff.value.trim(),
      animal_ids: seciliHayvanlar
    };
    try {
      if (plan) {
        await Api.put('/kesim-planlari/' + encodeURIComponent(plan.id), govde);
      } else {
        await Api.post('/kesim-planlari', govde);
      }
      Modal.kapat();
      bildir(plan ? 'Kesim planı düzeltildi.' : 'Kesim planı oluşturuldu.', null);
      if (yenile) yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}
