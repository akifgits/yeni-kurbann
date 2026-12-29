'use strict';
/* ============================================================
   ÇATI Kurban — ekranlar 8-11: Muhasebe, Bölgeler, Raporlar,
   Kullanıcılar + Dönem Yönetimi
   ============================================================ */
'use strict';

/* ============================================================
   8) MUHASEBE
   ============================================================ */
Gorunum.muhasebe = async function (hedef) {
  let tur = '';

  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Muhasebe', yukleniyorKutu(), '');
    try {
      const sonuc = await Api.get('/muhasebe', { tur, boy: 200 });
      const oz = sonuc.ozet || {};
      const items = sonuc.items || [];

      const kategoriSatir = (sonuc.kategoriler || []).map(k => `
        <tr>
          <td>${k.type === 'gelir' ? '<span class="rozet yesil">Gelir</span>' : '<span class="rozet kirmizi">Gider</span>'}</td>
          <td>${e(k.category)}</td>
          <td class="sag">${k.adet}</td>
          <td class="sag">${Bicim.para2(k.toplam)}</td>
        </tr>`).join('');

      const hareketSatir = items.map(k => `
        <tr>
          <td>${Bicim.tarih(k.entry_date)}</td>
          <td>${k.type === 'gelir' ? '<span class="rozet yesil">Gelir</span>' : '<span class="rozet kirmizi">Gider</span>'}</td>
          <td>${e(k.category)}</td>
          <td class="soluk">${e(k.description || '—')}</td>
          <td class="sag">${Bicim.para2(k.amount)}</td>
          <td><span class="rozet ${k.source === 'manuel' ? 'gri' : 'mavi'}">${k.source === 'manuel' ? 'Manuel' : 'Otomatik'}</span></td>
          <td class="sag">${k.source === 'manuel' ? `<button class="dugme kucuk tehlike" data-sil="${e(k.id)}">Sil</button>` : ''}</td>
        </tr>`).join('');

      hedef.innerHTML = sayfaKabuk('Muhasebe', `
        <div class="kpi-izgara">
          <div class="kpi vurgu"><div class="etiket">Gelir</div><div class="deger">${Bicim.para(oz.gelir)}</div></div>
          <div class="kpi risk"><div class="etiket">Gider</div><div class="deger">${Bicim.para(oz.gider)}</div></div>
          <div class="kpi ${Number(oz.kar) >= 0 ? 'vurgu' : 'risk'}">
            <div class="etiket">Kâr / Zarar</div><div class="deger">${Bicim.para(oz.kar)}</div></div>
        </div>

        <div class="kart">
          <div class="kart-baslik">Kategori Dökümü</div>
          <div class="tablo-sarmal">${kategoriSatir
            ? `<table class="tablo"><thead><tr><th>Tür</th><th>Kategori</th>
               <th class="sag">Adet</th><th class="sag">Toplam</th></tr></thead>
               <tbody>${kategoriSatir}</tbody></table>`
            : '<div class="bos-durum">Kayıt yok.</div>'}</div>
        </div>

        <div class="kart">
          <div class="arac-cubugu">
            <select id="mu-tur">
              <option value="">Tümü</option>
              <option value="gelir">Gelir</option>
              <option value="gider">Gider</option>
            </select>
            <div class="sag">
              <button class="dugme" id="mu-gider">+ Gider Ekle</button>
              <button class="dugme birincil" id="mu-yeni">+ Manuel Hareket</button>
            </div>
          </div>
          <div class="tablo-sarmal">${hareketSatir
            ? `<table class="tablo"><thead><tr><th>Tarih</th><th>Tür</th><th>Kategori</th>
               <th>Açıklama</th><th class="sag">Tutar</th><th>Kaynak</th><th></th></tr></thead>
               <tbody>${hareketSatir}</tbody></table>`
            : '<div class="bos-durum">Hareket yok.</div>'}</div>
        </div>`, '');

      if (tur) hedef.querySelector('#mu-tur').value = tur;
      hedef.querySelector('#mu-tur').addEventListener('change', ev => { tur = ev.target.value; ciz(); });
      hedef.querySelector('#mu-yeni').addEventListener('click', () => muhasebeFormu(ciz));
      hedef.querySelector('#mu-gider').addEventListener('click', () => muhasebeFormu(ciz, 'gider'));

      hedef.querySelectorAll('[data-sil]').forEach(b => {
        b.addEventListener('click', async () => {
          const ok = await Modal.onay('Kaydı Sil', 'Bu manuel muhasebe kaydı silinecek.', 'Sil', true);
          if (!ok) return;
          try {
            await Api.del('/muhasebe/' + b.dataset.sil);
            bildir('Kayıt silindi.', null);
            ciz();
          } catch (hata) { bildir(hata.message, 'hata'); }
        });
      });
    } catch (hata) {
      hedef.innerHTML = sayfaKabuk('Muhasebe', bosKutu(hata.message));
    }
  }

  await ciz();
};

function muhasebeFormu(yenile, onceTur) {
  const giderMi = onceTur === 'gider';
  const katOneri = [
    'Kurban Öncesi ve Sonrası Masraflar (Yem, Saman, Zincir, Poşet vs)',
    'Yem', 'Saman', 'Zincir', 'Poşet', 'Nakliye', 'Kira', 'Yakıt', 'Bağış'
  ].map(k => `<option value="${e(k)}">`).join('');

  const arka = Modal.ac(giderMi ? 'Gider Ekle' : 'Manuel Muhasebe Hareketi', `
    <form id="mu-form">
      <div class="form-izgara">
        <div class="alan"><label>Tür <span class="zorunlu">*</span></label>
          <select name="type"><option value="gelir"${giderMi ? '' : ' selected'}>Gelir</option><option value="gider"${giderMi ? ' selected' : ''}>Gider</option></select></div>
        <div class="alan"><label>Kategori <span class="zorunlu">*</span></label>
          <input name="category" required list="mu-kategori" placeholder="Kira, Yakıt, Bağış…"
            value="${giderMi ? e('Kurban Öncesi ve Sonrası Masraflar (Yem, Saman, Zincir, Poşet vs)') : ''}">
          <datalist id="mu-kategori">${katOneri}</datalist></div>
        <div class="alan"><label>Tutar <span class="zorunlu">*</span></label>
          <input name="amount" type="number" step="0.01" min="0.01" required></div>
        <div class="alan"><label>Tarih</label>
          <input name="entry_date" type="date" value="${Bicim.bugun()}"></div>
        <div class="alan tam"><label>Açıklama</label>
          <input name="description" placeholder="${giderMi ? 'Örn: 3 çuval yem, 2 poşet…' : ''}"></div>
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="mu-kaydet">Kaydet</button>`);

  arka.querySelector('#mu-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#mu-form');
    try {
      await Api.post('/muhasebe', {
        type: f.type.value,
        category: f.category.value.trim(),
        amount: f.amount.value,
        entry_date: f.entry_date.value,
        description: f.description.value.trim()
      });
      Modal.kapat();
      bildir('Kayıt eklendi.', null);
      if (yenile) yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}
