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
            <div class="sag"><button class="dugme birincil" id="mu-yeni">+ Manuel Hareket</button></div>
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

function muhasebeFormu(yenile) {
  const arka = Modal.ac('Manuel Muhasebe Hareketi', `
    <form id="mu-form">
      <div class="form-izgara">
        <div class="alan"><label>Tür <span class="zorunlu">*</span></label>
          <select name="type"><option value="gelir">Gelir</option><option value="gider">Gider</option></select></div>
        <div class="alan"><label>Kategori <span class="zorunlu">*</span></label>
          <input name="category" required placeholder="Kira, Yakıt, Bağış…"></div>
        <div class="alan"><label>Tutar <span class="zorunlu">*</span></label>
          <input name="amount" type="number" step="0.01" min="0.01" required></div>
        <div class="alan"><label>Tarih</label>
          <input name="entry_date" type="date" value="${Bicim.bugun()}"></div>
        <div class="alan tam"><label>Açıklama</label><input name="description"></div>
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

/* ============================================================
   10) RAPORLAR
   ============================================================ */
Gorunum.raporlar = async function (hedef) {
  let sekme = 'borclular';

  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Raporlar', `
      <div class="kart">
        <div class="sekmeler">
          <button data-sekme="borclular" class="${sekme === 'borclular' ? 'aktif' : ''}">Borçlu Listesi</button>
          <button data-sekme="islemler" class="${sekme === 'islemler' ? 'aktif' : ''}">İşlemler</button>
          <button data-sekme="odemeler" class="${sekme === 'odemeler' ? 'aktif' : ''}">Ödeme Hareketleri</button>
          <button data-sekme="bolgeler" class="${sekme === 'bolgeler' ? 'aktif' : ''}">Bölge Özeti</button>
        </div>
        <div id="r-icerik">${yukleniyorKutu()}</div>
      </div>`);

    hedef.querySelectorAll('[data-sekme]').forEach(b => {
      b.addEventListener('click', () => { sekme = b.dataset.sekme; ciz(); });
    });

    await icerikYukle();
  }

  async function icerikYukle() {
    const kutu = hedef.querySelector('#r-icerik');
    if (!kutu) return;
    kutu.innerHTML = yukleniyorKutu();
    try {
      if (sekme === 'borclular') {
        const s = await Api.get('/rapor/borclular', { boy: 200 });
        const items = s.items || [];
        kutu.innerHTML = items.length
          ? `<div class="tablo-sarmal"><table class="tablo"><thead><tr>
              <th>Müşteri</th><th>Telefon</th><th>Bölge</th><th>Hayvan</th>
              <th class="sag">Toplam</th><th class="sag">Ödenen</th><th class="sag">Kalan</th>
             </tr></thead><tbody>
             ${items.map(i => `<tr>
               <td><strong>${e(i.musteri)}</strong></td>
               <td>${e(Bicim.telefon(i.telefon))}</td>
               <td>${e(i.bolge || '—')}</td>
               <td class="mono">${e(i.tag_no)} / ${i.share_no}</td>
               <td class="sag">${Bicim.para(i.price)}</td>
               <td class="sag">${Bicim.para(i.paid_amount)}</td>
               <td class="sag uyari-metin"><strong>${Bicim.para(i.kalan)}</strong></td>
             </tr>`).join('')}</tbody></table></div>`
          : '<div class="bos-durum">Borçlu yok.</div>';
      }

      if (sekme === 'islemler') {
        const s = await Api.get('/rapor/islemler', { boy: 200 });
        const items = s.items || [];
        kutu.innerHTML = items.length
          ? `<div class="tablo-sarmal"><table class="tablo"><thead><tr>
              <th>Tarih</th><th>Müşteri</th><th>Hayvan</th><th>Bölge</th>
              <th class="sag">Fiyat</th><th class="sag">Ödenen</th><th>Ödeme</th><th>Aşama</th>
             </tr></thead><tbody>
             ${items.map(i => `<tr>
               <td>${Bicim.tarih(i.sale_date)}</td>
               <td>${e(i.musteri || '—')}</td>
               <td class="mono">${e(i.tag_no)} / ${i.share_no}</td>
               <td>${e(i.bolge || '—')}</td>
               <td class="sag">${Bicim.para(i.price)}</td>
               <td class="sag">${Bicim.para(i.paid_amount)}</td>
               <td>${odemeRozet(i.payment_status)}</td>
               <td>${asamaEtiket(i.stage)}</td>
             </tr>`).join('')}</tbody></table></div>`
          : '<div class="bos-durum">İşlem yok.</div>';
      }

      if (sekme === 'odemeler') {
        const s = await Api.get('/rapor/odeme-hareketleri', { boy: 200 });
        const items = s.items || [];
        kutu.innerHTML = items.length
          ? `<div class="tablo-sarmal"><table class="tablo"><thead><tr>
              <th>Tarih / Saat</th><th>Müşteri</th><th>Hayvan</th>
              <th class="sag">Tutar</th><th>Yöntem</th>
             </tr></thead><tbody>
             ${items.map(i => `<tr>
               <td>${Bicim.tarihSaat(i.paid_at)}</td>
               <td>${e(i.musteri || '—')}</td>
               <td class="mono">${e(i.tag_no || '—')}${i.share_no ? ' / ' + i.share_no : ''}</td>
               <td class="sag"><strong>${Bicim.para2(i.amount)}</strong></td>
               <td>${e(i.method)}</td>
             </tr>`).join('')}</tbody></table></div>`
          : '<div class="bos-durum">Ödeme yok.</div>';
      }

      if (sekme === 'bolgeler') {
        const s = await Api.get('/rapor/bolgeler');
        const items = s.items || [];
        kutu.innerHTML = items.length
          ? `<div class="tablo-sarmal"><table class="tablo"><thead><tr>
              <th>Bölge</th><th class="sag">Müşteri</th><th class="sag">Hisse</th>
              <th class="sag">Toplam</th><th class="sag">Ödenen</th><th class="sag">Kalan</th>
             </tr></thead><tbody>
             ${items.map(i => `<tr>
               <td><strong>${e(i.name)}</strong></td>
               <td class="sag">${i.musteri || 0}</td>
               <td class="sag">${i.hisse || 0}</td>
               <td class="sag">${Bicim.para(i.toplam)}</td>
               <td class="sag">${Bicim.para(i.odenen)}</td>
               <td class="sag ${Number(i.kalan) > 0 ? 'uyari-metin' : ''}">${Bicim.para(i.kalan)}</td>
             </tr>`).join('')}</tbody></table></div>`
          : '<div class="bos-durum">Bölge yok.</div>';
      }
    } catch (hata) {
      kutu.innerHTML = `<div class="bos-durum uyari-metin">${e(hata.message)}</div>`;
    }
  }

  await ciz();
};

/* ============================================================
   11) KULLANICILAR
   ============================================================ */
Gorunum.kullanicilar = async function (hedef) {
  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Kullanıcılar', yukleniyorKutu(),
      '<button class="dugme birincil" id="ku-yeni">+ Yeni Kullanıcı</button>');
    try {
      const [sonuc, bolgeler] = await Promise.all([
        Api.get('/kullanicilar', { boy: 200 }),
        Api.get('/bolgeler').catch(() => ({ items: [] }))
      ]);
      const items = sonuc.items || [];
      const bolgeMap = {};
      (bolgeler.items || []).forEach(b => { bolgeMap[b.id] = b.name; });

      const rolEtiket = { admin: 'admin', muhasebe: 'muhasebe', saha: 'saha' };
      const rolSinif = { admin: 'yesil', muhasebe: 'turuncu', saha: 'mavi' };

      hedef.innerHTML = sayfaKabuk('Kullanıcılar', `
        <div class="kart">
          <div class="tablo-sarmal">
            <table class="tablo"><thead><tr>
              <th>E-posta</th><th>Ad Soyad</th><th>Rol</th><th>Bölge</th>
              <th>Oturum</th><th>Son Giriş</th><th class="sag">İşlem</th>
            </tr></thead><tbody>
            ${items.map(u => `<tr>
              <td>${e(u.email)}</td>
              <td>${e(u.full_name || '—')}</td>
              <td><span class="rozet ${rolSinif[u.role] || 'gri'}">${rolEtiket[u.role] || e(u.role)}</span></td>
              <td>${u.region_id ? e(bolgeMap[u.region_id] || '—') : '<span class="soluk">—</span>'}</td>
              <td>${u.aktif_oturum || 0}</td>
              <td class="soluk">${u.last_login_at ? Bicim.tarihSaat(u.last_login_at) : '—'}</td>
              <td class="sag">
                <div class="dugme-grup" style="justify-content:flex-end">
                  <button class="dugme kucuk" data-duzenle="${e(u.id)}">Düzenle</button>
                  ${u.kilitli ? `<button class="dugme kucuk" data-kilit="${e(u.id)}">Kilit Aç</button>` : ''}
                  <button class="dugme kucuk" data-sifre="${e(u.id)}">Şifre</button>
                  <button class="dugme kucuk tehlike" data-pasif="${e(u.id)}">Devre Dışı</button>
                </div>
              </td>
            </tr>`).join('')}
            </tbody></table>
          </div>
        </div>`, '<button class="dugme birincil" id="ku-yeni">+ Yeni Kullanıcı</button>');

      hedef.querySelector('#ku-yeni').addEventListener('click', () => kullaniciFormu(null, ciz, bolgeler.items || []));

      hedef.querySelectorAll('[data-duzenle]').forEach(b => {
        b.addEventListener('click', () => kullaniciFormu(b.dataset.duzenle, ciz, bolgeler.items || []));
      });

      hedef.querySelectorAll('[data-sifre]').forEach(b => {
        b.addEventListener('click', () => sifreFormu(b.dataset.sifre, ciz));
      });

      hedef.querySelectorAll('[data-kilit]').forEach(b => {
        b.addEventListener('click', async () => {
          try {
            await Api.post('/kullanicilar/' + b.dataset.kilit + '/kilit-ac');
            bildir('Kilit açıldı.', null);
            ciz();
          } catch (hata) { bildir(hata.message, 'hata'); }
        });
      });

      hedef.querySelectorAll('[data-pasif]').forEach(b => {
        b.addEventListener('click', async () => {
          const ok = await Modal.onay('Devre Dışı Bırak',
            'Kullanıcı giriş yapamayacak. Kaydı silinmez. Onaylıyor musunuz?', 'Devre Dışı', true);
          if (!ok) return;
          try {
            await Api.post('/kullanicilar/' + b.dataset.pasif + '/devre-disi');
            bildir('Kullanıcı devre dışı bırakıldı.', null);
            ciz();
          } catch (hata) { bildir(hata.message, 'hata'); }
        });
      });
    } catch (hata) {
      hedef.innerHTML = sayfaKabuk('Kullanıcılar', bosKutu(hata.message));
    }
  }

  await ciz();
};

function kullaniciFormu(id, yenile, bolgeler) {
  const bolgeSec = trSirala(bolgeler, 'name')
    .map(b => `<option value="${e(b.id)}">${e(b.name)}</option>`).join('');

  const arka = Modal.ac(id ? 'Kullanıcıyı Düzenle' : 'Yeni Kullanıcı', `
    <form id="ku-form">
      <div class="form-izgara">
        ${id ? '' : `
        <div class="alan"><label>E-posta <span class="zorunlu">*</span></label>
          <input name="email" type="email" required></div>
        <div class="alan"><label>Geçici Şifre <span class="zorunlu">*</span></label>
          <input name="password" type="text" required minlength="8">
          <span class="ipucu">En az 8 karakter. Kullanıcı ilk girişte değiştirir.</span></div>`}
        <div class="alan"><label>Ad Soyad <span class="zorunlu">*</span></label>
          <input name="full_name" required></div>
        <div class="alan"><label>Rol <span class="zorunlu">*</span></label>
          <select name="role">
            <option value="admin">Admin — tam yetki</option>
            <option value="muhasebe">Muhasebe — finansal modüller</option>
            <option value="saha">Saha — kendi bölgesi</option>
          </select></div>
        <div class="alan gizli" id="ku-bolge-alan"><label>Bölge <span class="zorunlu">*</span></label>
          <select name="region_id"><option value="">— Seç —</option>${bolgeSec}</select>
          <span class="ipucu">Saha rolü için zorunludur.</span></div>
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="ku-kaydet">Kaydet</button>`, false);

  const rolSec = arka.querySelector('[name="role"]');
  const bolgeAlan = arka.querySelector('#ku-bolge-alan');

  function rolGuncelle() {
    bolgeAlan.classList.toggle('gizli', rolSec.value !== 'saha');
  }
  rolSec.addEventListener('change', rolGuncelle);

  if (id) {
    Api.get('/kullanicilar/' + id).then(r => {
      const u = r.user;
      arka.querySelector('[name="full_name"]').value = u.full_name || '';
      rolSec.value = u.role;
      if (u.region_id) arka.querySelector('[name="region_id"]').value = u.region_id;
      rolGuncelle();
    }).catch(e2 => {});
  }

  arka.querySelector('#ku-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#ku-form');
    const govde = {
      full_name: f.full_name.value.trim(),
      role: f.role.value,
      region_id: f.role.value === 'saha' ? f.region_id.value : ''
    };
    if (!id) {
      govde.email = f.email.value.trim();
      govde.password = f.password.value;
    }
    try {
      if (id) await Api.put('/kullanicilar/' + id, govde);
      else await Api.post('/kullanicilar', govde);
      Modal.kapat();
      bildir(id ? 'Kullanıcı güncellendi.' : 'Kullanıcı oluşturuldu. Geçici şifreyi iletmeyi unutmayın.', null);
      if (yenile) yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}

function sifreFormu(id, yenile) {
  const arka = Modal.ac('Geçici Şifre Belirle', `
    <form id="sf-form">
      <div class="form-izgara">
        <div class="alan tam"><label>Yeni geçici şifre <span class="zorunlu">*</span></label>
          <input name="password" type="text" required minlength="8">
          <span class="ipucu">En az 8 karakter. Tüm açık oturumlar kapanır.</span></div>
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="sf-kaydet">Belirle</button>`);

  arka.querySelector('#sf-kaydet').addEventListener('click', async () => {
    const sifre = arka.querySelector('[name="password"]').value;
    try {
      await Api.post('/kullanicilar/' + id + '/sifre-sifirla', { password: sifre });
      Modal.kapat();
      bildir('Geçici şifre belirlendi.', null);
      if (yenile) yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}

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

/* ============================================================
   YEDEK
   ============================================================ */
Gorunum.yedek = async function (hedef) {
  hedef.innerHTML = sayfaKabuk('Yedek', `
    <div class="kart">
      <div class="kart-baslik">Veritabanı Yedeği</div>
      <div class="kart-govde">
        <p style="margin:0 0 14px">
          Veritabanı yedeğini SQL olarak indirir; dosyayı güvenli bir yerde saklayın.
        </p>
        <button class="dugme birincil" id="yd-indir">Yedeği indir</button>
        <p class="soluk kucuk-yazi" style="margin:12px 0 0">
          Dosya geri yükleme için phpMyAdmin → İçe Aktarma ekranında kullanılabilir.
          İndirme işlemi denetim kaydına yazılır.
        </p>
      </div>
    </div>`);

  hedef.querySelector('#yd-indir').addEventListener('click', async () => {
    const dugme = hedef.querySelector('#yd-indir');
    if (!dugme || dugme.disabled) return;
    const eskiMetin = dugme.textContent;
    dugme.disabled = true;
    dugme.textContent = 'Hazırlanıyor…';
    try {
      const yanit = await fetch(API_KOK + '/admin/yedek', {
        headers: { 'Authorization': 'Bearer ' + Oturum.token() }
      });
      if (!yanit.ok) {
        let mesaj = 'Yedek indirilemedi.';
        try {
          const v = await yanit.json();
          if (v && v.error) mesaj = v.error;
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
      const ad = m ? m[1] : ('yedek_' + Bicim.bugun() + '.sql');
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = ad;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(a.href);
      bildir('Yedek indirildi.', null);
    } catch (hata) {
      bildir(hata.message, 'hata');
    } finally {
      dugme.disabled = false;
      dugme.textContent = eskiMetin;
    }
  });
};

/* ============================================================
   12) SIRADA SENDE — panel yapılacaklar listesi (admin)
   ============================================================ */
Gorunum.yapilacaklar = async function (hedef) {
  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Sırada Sende', yukleniyorKutu(),
      '<button class="dugme birincil" id="yd-yeni">+ Yeni Madde</button>');

    let sonuc;
    try {
      sonuc = await Api.get('/yapilacaklar');
    } catch (hata) {
      hedef.innerHTML = sayfaKabuk('Sırada Sende', bosKutu(hata.message),
        '<button class="dugme birincil" id="yd-yeni">+ Yeni Madde</button>');
      hedef.querySelector('#yd-yeni').addEventListener('click', () => maddeFormu(ciz));
      return;
    }

    const items = sonuc.items || [];
    const o = sonuc.ozet || { toplam: 0, acik: 0, biten: 0, yuzde: 0 };

    const ilerleme = `
      <div class="kart">
        <div class="kart-govde">
          <div class="dugme-grup" style="justify-content:space-between">
            <div>
              <strong>${o.biten} / ${o.toplam}</strong> tamamlandı
              <span class="soluk kucuk-yazi">· ${o.acik} madde açık</span>
            </div>
            <div class="soluk kucuk-yazi">%${o.yuzde}</div>
          </div>
          <div style="height:8px;background:#eef2f1;border-radius:99px;margin-top:10px;overflow:hidden">
            <div style="height:100%;width:${o.yuzde}%;background:var(--yesil);transition:width .2s"></div>
          </div>
        </div>
      </div>`;

    const satirlar = items.map(m => {
      const bitti = !!m.done_at;
      return `<tr data-id="${e(m.id)}" style="${bitti ? 'opacity:.65' : ''}">
        <td style="width:44px">
          <button class="dugme kucuk" data-tamam="${e(m.id)}"
                  aria-label="${bitti ? 'Geri al' : 'Tamamlandı olarak işaretle'}"
                  title="${bitti ? 'Geri al' : 'Tamamlandı olarak işaretle'}">${bitti ? '✓' : '○'}</button>
        </td>
        <td>
          <div style="${bitti ? 'text-decoration:line-through' : 'font-weight:600'}">${e(m.item)}</div>
          ${m.note ? `<div class="soluk kucuk-yazi" style="margin-top:3px">${e(m.note)}</div>` : ''}
          ${bitti && m.yapan ? `<div class="soluk kucuk-yazi" style="margin-top:3px">✓ ${e(m.yapan)} · ${Bicim.tarihSaat(m.done_at)}</div>` : ''}
        </td>
        <td class="sag" style="white-space:nowrap">
          ${m.link ? `<button class="dugme kucuk" data-git="${e(m.link)}">Git</button>` : ''}
          <button class="dugme kucuk" data-duzenle="${e(m.id)}">Düzenle</button>
          <button class="dugme kucuk tehlike" data-sil="${e(m.id)}">Sil</button>
        </td>
      </tr>`;
    }).join('');

    hedef.innerHTML = sayfaKabuk('Sırada Sende', ilerleme + `
      <div class="kart">
        <div class="kart-baslik">Kontrol Listesi <span class="sag"></span></div>
        ${items.length
          ? `<div class="tablo-sarmal"><table class="tablo"><tbody>${satirlar}</tbody></table></div>`
          : '<div class="bos-durum">Liste boş. “+ Yeni Madde” ile ekleyebilirsin.</div>'}
      </div>
      <div class="uyari-cubuk">
        Bu liste <strong>veritabanında</strong> tutulur ve yalnız yöneticiye görünür.
        Geliştirme notları için ayrı dosya kullanılır: <code>YAPILACAKLAR.md</code>.
      </div>`,
      '<button class="dugme birincil" id="yd-yeni">+ Yeni Madde</button>');

    hedef.querySelector('#yd-yeni').addEventListener('click', () => maddeFormu(ciz));

    hedef.querySelectorAll('[data-tamam]').forEach(b => {
      b.addEventListener('click', async () => {
        b.disabled = true;
        try {
          await Api.post('/yapilacaklar/' + b.dataset.tamam + '/tamamla');
          await ciz();
        } catch (hata) {
          bildir(hata.message, 'hata');
          b.disabled = false;
        }
      });
    });

    hedef.querySelectorAll('[data-git]').forEach(b => {
      b.addEventListener('click', () => Uygulama.sayfaAc(b.dataset.git));
    });

    hedef.querySelectorAll('[data-duzenle]').forEach(b => {
      const m = items.find(x => x.id === b.dataset.duzenle);
      if (!m) return;
      b.addEventListener('click', () => maddeFormu(ciz, m));
    });

    hedef.querySelectorAll('[data-sil]').forEach(b => {
      b.addEventListener('click', async () => {
        const ok = await Modal.onay('Maddeyi sil',
          'Bu madde listeden kalıcı olarak silinecek. Devam edilsin mi?', 'Sil', true);
        if (!ok) return;
        try {
          await Api.del('/yapilacaklar/' + b.dataset.sil);
          bildir('Madde silindi.');
          await ciz();
        } catch (hata) {
          bildir(hata.message, 'hata');
        }
      });
    });
  }

  await ciz();
};

/** Yeni madde / düzenleme penceresi */
function maddeFormu(yenile, mevcut) {
  const duzenleme = !!mevcut;
  const linkler = [
    ['', '— Bağlantı yok —'],
    ['panel', 'Genel Bakış'], ['bolgeler', 'Bölgeler'], ['musteriler', 'Müşteriler'],
    ['hayvanlar', 'Hayvanlar'], ['hisseler', 'Hisseler'], ['odemeler', 'Ödeme Takibi'],
    ['kesim', 'Kesim Planlama'], ['dagitim', 'Et Dağıtımı'], ['muhasebe', 'Muhasebe'],
    ['raporlar', 'Raporlar'], ['kullanicilar', 'Kullanıcılar'], ['donem', 'Dönem Yönetimi']
  ];

  const arka = Modal.ac(duzenleme ? 'Maddeyi Düzenle' : 'Yeni Madde', `
    <form id="yd-form">
      <div class="form-izgara">
        <div class="alan tam"><label>Madde <span class="zorunlu">*</span></label>
          <input name="item" maxlength="200" required value="${duzenleme ? e(mevcut.item) : ''}"></div>
        <div class="alan tam"><label>Not</label>
          <input name="note" maxlength="500" value="${duzenleme ? e(mevcut.note || '') : ''}">
          <span class="ipucu">İsteğe bağlı açıklama.</span></div>
        <div class="alan tam"><label>Git düğmesi</label>
          <select name="link">
            ${linkler.map(([k, ad]) => `<option value="${k}"${duzenleme && (mevcut.link || '') === k ? ' selected' : ''}>${e(ad)}</option>`).join('')}
          </select>
          <span class="ipucu">Seçilirse maddenin yanında “Git” düğmesi çıkar.</span></div>
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="yd-kaydet">${duzenleme ? 'Kaydet' : 'Ekle'}</button>`);

  arka.querySelector('#yd-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#yd-form');
    const govde = {
      item: f.item.value.trim(),
      note: f.note.value.trim(),
      link: f.link.value
    };
    if (!govde.item) { bildir('Madde adı zorunlu.', 'hata'); return; }

    const dugme = arka.querySelector('#yd-kaydet');
    dugme.disabled = true;
    try {
      if (duzenleme) {
        await Api.put('/yapilacaklar/' + mevcut.id, govde);
      } else {
        await Api.post('/yapilacaklar', govde);
      }
      Modal.kapat();
      bildir(duzenleme ? 'Madde güncellendi.' : 'Madde eklendi.');
      if (typeof yenile === 'function') await yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
      dugme.disabled = false;
    }
  });
}
