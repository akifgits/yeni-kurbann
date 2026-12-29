'use strict';
/* ============================================================
   2) MÜŞTERİLER
   ============================================================ */
// Türk telefonunu uluslararası biçime çevir: 0555… / 555… / +90555… → 90555…
function telRakamlar(tel) {
  const d = String(tel || '').replace(/\D/g, '');
  if (!d) return '';
  if (d.startsWith('90')) return d;
  if (d.startsWith('0')) return '90' + d.slice(1);
  if (d.length === 10) return '90' + d;
  return d;
}

Gorunum.musteriler = async function (hedef) {
  let arama = '';
  let bolgeFiltre = '';

  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Müşteriler', `
      <div class="kart">
        <div class="arac-cubugu">
          <input type="search" id="m-ara" placeholder="İsim veya telefon ara…" value="${e(arama)}">
          <select id="m-bolge"><option value="">Tüm bölgeler</option></select>
          <div class="sag">
            <button class="dugme birincil" id="m-yeni">+ Yeni Müşteri</button>
          </div>
        </div>
        <div id="m-liste">${yukleniyorKutu()}</div>
      </div>`);

    // Bölge listesi
    try {
      const [bolgeler] = await Promise.all([Api.get('/bolgeler')]);
      const sec = hedef.querySelector('#m-bolge');
      if (sec) {
        trSirala(bolgeler.items || [], 'name').forEach(b => {
          const o = document.createElement('option');
          o.value = b.id;
          o.textContent = b.name;
          if (b.id === bolgeFiltre) o.selected = true;
          sec.appendChild(o);
        });
      }
    } catch (e2) { /* bölge yoksa sorun değil */ }

    await listele();

    hedef.querySelector('#m-ara').addEventListener('input', debounce(ev => {
      arama = (ev.target ? ev.target.value : ''); listele();
    }, 300));

    hedef.querySelector('#m-bolge').addEventListener('change', ev => {
      bolgeFiltre = ev.target.value; listele();
    });

    hedef.querySelector('#m-yeni').addEventListener('click', () => musteriFormu(null, ciz));
  }

  async function listele() {
    const kutu = hedef.querySelector('#m-liste');
    if (!kutu) return;
    kutu.innerHTML = yukleniyorKutu();
    try {
      const sonuc = await Api.get('/musteriler', { q: arama, bolge: bolgeFiltre, boy: 100 });
      const items = trSirala(sonuc.items || [], 'name');

      if (!items.length) {
        kutu.innerHTML = '<div class="bos-durum">Müşteri bulunamadı.</div>';
        return;
      }

      kutu.innerHTML = `<div class="tablo-sarmal"><table class="tablo">
        <thead><tr>
          <th>Müşteri</th><th>Telefon</th><th>Bölge</th>
          <th class="sag">Toplam</th><th class="sag">Ödenen</th><th class="sag">Kalan</th>
          <th>Vekalet</th><th>WhatsApp</th><th>SMS</th><th>Harita</th><th>İzin</th><th class="sag">İşlem</th>
        </tr></thead><tbody>
        ${items.map(m => {
          const kalan = Number(m.toplam || 0) - Number(m.odenen || 0);
          return `<tr>
            <td><strong>${e(m.name)}</strong></td>
            <td>${Bicim.telefon(m.phone)}</td>
            <td>${e(m.bolge_adi || '—')}</td>
            <td class="sag">${Bicim.para(m.toplam)}</td>
            <td class="sag">${Bicim.para(m.odenen)}</td>
            <td class="sag ${kalan > 0 ? 'uyari-metin' : ''}">${Bicim.para(kalan)}</td>
            <td>${m.vekalet ? '<span class="rozet yesil">Var</span>' : '<span class="rozet kirmizi">Yok</span>'}</td>
            <td>${telRakamlar(m.phone)
              ? `<a class="dugme kucuk" href="https://wa.me/${telRakamlar(m.phone)}?text=${encodeURIComponent(`Merhaba ${m.name}, ÇATI Kurban Organizasyonu ile ilgili sizinle iletişime geçiyoruz.`)}" target="_blank" rel="noopener" title="WhatsApp'ta yaz" aria-label="WhatsApp'ta yaz">💬</a>`
              : '<span class="soluk">—</span>'}</td>
            <td>${telRakamlar(m.phone)
              ? `<a class="dugme kucuk" href="sms:+${telRakamlar(m.phone)}" title="SMS gönder" aria-label="SMS gönder">✉️</a>`
              : '<span class="soluk">—</span>'}</td>
            <td>${m.address
              ? `<a class="dugme kucuk" href="https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(m.address)}" target="_blank" rel="noopener" title="Haritada aç" aria-label="Haritada aç">📍</a>`
              : '<span class="soluk" title="Adres yok">—</span>'}</td>
            <td>${m.ticari_ileti_izni ? '<span class="rozet yesil">Var</span>' : '<span class="rozet kirmizi">Yok</span>'}</td>
            <td class="sag">
              <div class="dugme-grup" style="justify-content:flex-end">
                <button class="dugme kucuk" data-detay="${e(m.id)}">Detay</button>
                <button class="dugme kucuk" data-duzenle="${e(m.id)}">Düzenle</button>
              </div>
            </td>
          </tr>`;
        }).join('')}
        </tbody></table></div>`;

      kutu.querySelectorAll('[data-detay]').forEach(b => {
        b.addEventListener('click', () => musteriDetay(b.dataset.detay, ciz));
      });
      kutu.querySelectorAll('[data-duzenle]').forEach(b => {
        b.addEventListener('click', () => musteriFormu(b.dataset.duzenle, ciz));
      });
    } catch (hata) {
      kutu.innerHTML = `<div class="bos-durum uyari-metin">${e(hata.message)}</div>`;
    }
  }

  await ciz();
};

async function musteriDetay(id, yenile) {
  const arka = Modal.ac('Müşteri Detayı', yukleniyorKutu(), '', true);
  try {
    const { customer: m } = await Api.get('/musteriler/' + id);

    const hisseSatir = (m.hisseler || []).map(h => `
      <tr>
        <td>${h.year}</td>
        <td class="mono">${e(h.tag_no)} / ${h.share_no}</td>
        <td class="sag">${Bicim.para(h.price)}</td>
        <td class="sag">${Bicim.para(h.paid_amount)}</td>
        <td class="sag">${Bicim.para(Math.max(0, Number(h.price || 0) - Number(h.paid_amount || 0)))}</td>
        <td>${odemeRozet(h.payment_status)}</td>
        <td>${asamaEtiket(h.stage)}</td>
      </tr>`).join('');

    const odemeSatir = (m.odemeler || []).map(o => `
      <tr>
        <td>${Bicim.tarihSaat(o.paid_at)}</td>
        <td class="sag">${Bicim.para2(o.amount)}</td>
        <td>${e(o.method)}</td>
        <td>${e(o.description || '—')}</td>
      </tr>`).join('');

    arka.querySelector('.modal-govde').innerHTML = `
      <div class="form-izgara" style="margin-bottom:20px">
        <div class="alan"><label>Ad Soyad</label><div><strong>${e(m.name)}</strong></div></div>
        <div class="alan"><label>Telefon</label><div>${Bicim.telefon(m.phone)}</div></div>
        <div class="alan"><label>İkinci Telefon</label><div>${Bicim.telefon(m.phone2)}</div></div>
        <div class="alan"><label>Bölge</label><div>${e(m.bolge_adi || '—')}</div></div>
        <div class="alan"><label>Referans (Kimi Tanıyor)</label><div>${e(m.ref_name || '—')}</div></div>
        <div class="alan tam"><label>Adres</label><div>${e(m.address || '—')}</div></div>
        <div class="alan tam"><label>Not</label><div>${e(m.notes || '—')}</div></div>
      </div>
      <div class="kpi-izgara" style="margin-bottom:20px">
        <div class="kpi"><div class="etiket">Toplam</div><div class="deger">${Bicim.para(m.toplam)}</div></div>
        <div class="kpi vurgu"><div class="etiket">Ödenen</div><div class="deger">${Bicim.para(m.odenen)}</div></div>
        <div class="kpi risk"><div class="etiket">Kalan</div><div class="deger">${Bicim.para(m.kalan)}</div></div>
      </div>
      <div class="kart">
        <div class="kart-baslik">Hisse Geçmişi</div>
        <div class="tablo-sarmal">${hisseSatir
          ? `<table class="tablo"><thead><tr><th>Dönem</th><th>Hayvan</th>
             <th class="sag">Fiyat</th><th class="sag">Ödenen</th><th class="sag">Kalan</th><th>Ödeme</th><th>Aşama</th>
             </tr></thead><tbody>${hisseSatir}</tbody></table>`
          : '<div class="bos-durum">Hisse yok.</div>'}</div>
      </div>
      <div class="kart">
        <div class="kart-baslik">Ödemeler</div>
        <div class="tablo-sarmal">${odemeSatir
          ? `<table class="tablo"><thead><tr><th>Tarih</th><th class="sag">Tutar</th>
             <th>Yöntem</th><th>Açıklama</th></tr></thead><tbody>${odemeSatir}</tbody></table>`
          : '<div class="bos-durum">Ödeme yok.</div>'}</div>
      </div>`;
  } catch (hata) {
    arka.querySelector('.modal-govde').innerHTML =
      `<p class="uyari-metin">${e(hata.message)}</p>`;
  }
}

async function musteriFormu(id, yenile) {
  let m = { name: '', phone: '', phone2: '', address: '', region_id: '', ref_name: '', notes: '', vekalet: false,
            ticari_ileti_izni: false, tc_son2: null };

  if (id) {
    try {
      const r = await Api.get('/musteriler/' + id);
      m = r.customer;
    } catch (hata) { bildir(hata.message, 'hata'); return; }
  }

  let bolgeler = [];
  try { bolgeler = (await Api.get('/bolgeler')).items || []; } catch (e2) {}

  const bolgeSecenek = trSirala(bolgeler, 'name')
    .map(b => `<option value="${e(b.id)}"${b.id === m.region_id ? ' selected' : ''}>${e(b.name)}</option>`)
    .join('');

  const arka = Modal.ac(id ? 'Müşteriyi Düzenle' : 'Yeni Müşteri', `
    <form id="m-form" novalidate>
      <div class="form-izgara">
        <div class="alan"><label>Ad Soyad <span class="zorunlu">*</span></label>
          <input name="name" value="${e(m.name)}" required></div>
        <div class="alan"><label>Telefon</label>
          <input name="phone" value="${e(m.phone || '')}" placeholder="0555 111 22 33"></div>
        <div class="alan"><label>İkinci Telefon</label>
          <input name="phone2" value="${e(m.phone2 || '')}" placeholder="0555 444 55 66"></div>
        <div class="alan"><label>Bölge <span class="zorunlu">*</span></label>
          <select name="region_id" required><option value="">— Seç —</option>${bolgeSecenek}</select></div>
        <div class="alan"><label>Referans (Kimi Tanıyor)</label>
          <input name="ref_name" value="${e(m.ref_name || '')}" maxlength="120" placeholder="Örn: Ahmet'in arkadaşı">
          <span class="ipucu">Müşteriyi kimin getirdiğini / kimi tanıdığını yazın.</span></div>
        <div class="alan"><label>TC Kimlik No</label>
          <input name="tc" placeholder="${m.tc_son2 ? 'Değiştirmek için yazın' : 'Yalnız yönetici'}" maxlength="11">
          <span class="ipucu">${m.tc_son2 ? 'Kayıtlı: ' + Bicim.tcMaske(m.tc_son2) : 'Kayıtlı TC yok'}</span></div>
        <div class="alan tam"><label>Adres</label>
          <textarea name="address">${e(m.address || '')}</textarea></div>
        <div class="alan tam"><label>Not</label>
          <textarea name="notes">${e(m.notes || '')}</textarea></div>
        <div class="alan tam">
          <div class="onay-kutu">
            <input type="checkbox" name="vekalet" id="m-vek" ${m.vekalet ? 'checked' : ''}>
            <label for="m-vek">Vekalet alındı</label>
          </div>
        </div>
        <div class="alan tam">
          <div class="onay-kutu">
            <input type="checkbox" name="ticari_ileti_izni" id="m-izni" ${m.ticari_ileti_izni ? 'checked' : ''}>
            <label for="m-izni">Tanıtım ve duyuru mesajı gönderilebilir (açık rıza alındı)</label>
          </div>
          <span class="ipucu">Bu kutu işaretlenmezse toplu tanıtım mesajı gönderilemez.</span>
        </div>
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="m-kaydet">Kaydet</button>`);

  arka.querySelector('#m-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#m-form');
    const govde = {
      name: f.name.value.trim(),
      phone: f.phone.value.trim(),
      phone2: f.phone2.value.trim(),
      address: f.address.value.trim(),
      region_id: f.region_id.value,
      ref_name: f.ref_name.value.trim(),
      notes: f.notes.value.trim(),
      vekalet: f.vekalet.checked,
      ticari_ileti_izni: f.ticari_ileti_izni.checked
    };
    const tc = f.tc.value.trim();
    if (tc) govde.tc = tc;

    arka.querySelectorAll('.hata').forEach(x => x.remove());
    try {
      if (id) await Api.put('/musteriler/' + id, govde);
      else await Api.post('/musteriler', govde);
      Modal.kapat();
      bildir('Müşteri kaydedildi.', null);
      if (yenile) yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}

function alanHatalariGoster(kok, alanlar) {
  if (!alanlar) return;
  Object.keys(alanlar).forEach(ad => {
    const giris = kok.querySelector(`[name="${ad}"]`);
    if (!giris) return;
    giris.classList.add('hatali');
    const span = document.createElement('span');
    span.className = 'hata';
    span.textContent = alanlar[ad];
    giris.parentNode.appendChild(span);
  });
}

