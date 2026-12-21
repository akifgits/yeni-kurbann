'use strict';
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
