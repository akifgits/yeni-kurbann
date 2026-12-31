'use strict';
/* ============================================================
   3) HAYVANLAR
   ============================================================ */
Gorunum.hayvanlar = async function (hedef) {
  let tur = '', arama = '';
  let sonItems = [];

  function excelIndir() {
    const hucre = v => {
      let s = String(v ?? '');
      if (/^[=+\-@]/.test(s)) s = "'" + s;
      return '"' + s.replace(/"/g, '""') + '"';
    };
    const baslik = ['Tür', 'Küpe No', 'Irk', 'Canlı Kilo', 'Kesimhane', 'Kesim Sırası', 'Toplam Satış Fiyatı', 'Hisse Fiyatı', 'Hisse Sayısı', 'Satılan', 'Kalan', 'Durum'];
    const satirlar = sonItems.map(a => [
      a.type === 'BBAS' ? 'B.BAŞ' : 'K.BAŞ', a.tag_no, a.breed || '', a.live_weight ?? '',
      a.slaughterhouse || '', a.kesim_sirasi == null ? '' : a.kesim_sirasi,
      a.sale_price, a.share_price, a.share_count,
      a.satilan_hisse || 0, a.bos_hisse || 0, a.status,
    ].map(hucre).join(','));
    const csv = '\ufeff' + [baslik.map(hucre).join(','), ...satirlar].join('\r\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'hayvanlar.csv';
    a.click();
    URL.revokeObjectURL(a.href);
  }

  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Hayvanlar', `
      <p class="soluk" id="h-ozet" style="margin:2px 0 14px"></p>
      <div class="filtre-cubugu" role="group" aria-label="Tür filtresi">
        <button type="button" class="filtre-chip${tur === '' ? ' aktif' : ''}" data-tur="">Tümü</button>
        <button type="button" class="filtre-chip${tur === 'BBAS' ? ' aktif' : ''}" data-tur="BBAS">B.BAŞ</button>
        <button type="button" class="filtre-chip${tur === 'KBAS' ? ' aktif' : ''}" data-tur="KBAS">K.BAŞ</button>
        <input type="search" id="h-ara" placeholder="Küpe no veya ırk ara…" value="${e(arama)}" style="margin-left:auto">
      </div>
      <div class="kart"><div id="h-liste">${yukleniyorKutu()}</div></div>`,
      `<span class="dugme-grup"><button type="button" class="dugme kucuk" id="h-excel">↓ Excel</button><button type="button" class="dugme birincil kucuk" id="h-yeni">+ Yeni Hayvan</button></span>`);

    await listele();

    hedef.querySelector('#h-ara').addEventListener('input', debounce(ev => { arama = (ev.target ? ev.target.value : ''); listele(); }, 300));
    hedef.querySelectorAll('[data-tur]').forEach(b => {
      b.addEventListener('click', () => { tur = b.dataset.tur; ciz(); });
    });
    hedef.querySelector('#h-yeni').addEventListener('click', () => hayvanFormu(null, ciz));
    hedef.querySelector('#h-excel').addEventListener('click', excelIndir);
  }

  async function listele() {
    const kutu = hedef.querySelector('#h-liste');
    if (!kutu) return;
    kutu.innerHTML = yukleniyorKutu();
    try {
      const sonuc = await Api.get('/hayvanlar', { q: arama, tur, boy: 100 });
      const items = sonuc.items || [];
      sonItems = items;
      const ozetEl = hedef.querySelector('#h-ozet');
      if (ozetEl) ozetEl.textContent = items.length + ' hayvan · ' + items.reduce((t, a) => t + (a.satilan_hisse || 0), 0) + ' hisse satıldı';
      if (!items.length) {
        kutu.innerHTML = '<div class="bos-durum">Hayvan bulunamadı. Önce bir dönem açın.</div>';
        return;
      }
      kutu.innerHTML = `<div class="tablo-sarmal"><table class="tablo">
        <thead><tr>
          <th>Tür</th><th class="sag">Sıra</th><th>Küpe No</th><th>Kesimhane</th>
          <th class="sag">Toplam Fiyat</th><th class="sag">Hisse Fiyatı</th>
          <th class="sag">Hisse</th><th class="sag">Satılan</th><th class="sag">Kalan</th>
          <th>Durum</th><th class="sag">İşlem</th>
        </tr></thead><tbody>
        ${items.map(a => `<tr>
          <td><span class="rozet ${a.type === 'BBAS' ? 'yesil' : 'turuncu'}">${a.type === 'BBAS' ? 'B.BAŞ' : 'K.BAŞ'}</span></td>
          <td class="sag">${a.kesim_sirasi == null ? '—' : Number(a.kesim_sirasi)}</td>
          <td class="mono"><strong>${e(a.tag_no)}</strong></td>
          <td>${e(a.slaughterhouse || '—')}</td>
          <td class="sag">${Bicim.para(a.sale_price)}</td>
          <td class="sag"><strong style="color:var(--yesil)">${Bicim.para(a.share_price)}</strong></td>
          <td class="sag">${a.share_count ?? ((a.satilan_hisse || 0) + (a.bos_hisse || 0))}</td>
          <td class="sag"><strong style="color:var(--yesil)">${a.satilan_hisse || 0}</strong></td>
          <td class="sag">${a.bos_hisse || 0}</td>
          <td><span class="rozet ${a.status === 'Kesildi' ? 'yesil' : a.status === 'Kesimde' || a.status === 'Hasta' ? 'turuncu' : a.status === 'Öldü' ? 'kirmizi' : 'gri'}">${e(a.status)}</span></td>
          <td class="sag"><div class="dugme-grup" style="justify-content:flex-end">
            ${a.status === 'Hasta' || a.status === 'Öldü'
              ? '<span class="rozet kirmizi">Satılamaz</span>'
              : a.type === 'KBAS' || Number(a.share_count) === 1
                ? ''
                : Number(a.bos_hisse || 0) > 0
                  ? `<button class="dugme kucuk" data-ac="${e(a.id)}">Hisse Sat</button>`
                  : '<span class="rozet kirmizi">Dolu</span>'}
            <button class="dugme kucuk" data-duzenle="${e(a.id)}" title="Düzenle" aria-label="Düzenle">✎</button>
            <button class="dugme kucuk" data-sil="${e(a.id)}" title="Sil" aria-label="Sil" style="color:var(--kirmizi)">🗑</button>
          </div></td>
        </tr>`).join('')}
        </tbody></table></div>`;

      kutu.querySelectorAll('[data-ac]').forEach(b => {
        b.addEventListener('click', () => hayvanDetay(b.dataset.ac, ciz));
      });

      kutu.querySelectorAll('[data-duzenle]').forEach(b => {
        b.addEventListener('click', () => hayvanFormu(b.dataset.duzenle, ciz));
      });

      kutu.querySelectorAll('[data-sil]').forEach(b => {
        b.addEventListener('click', async () => {
          const ok = await Modal.onay('Hayvanı sil',
            'Bu hayvan kalıcı olarak silinecek. Satılmış hissesi varsa silinemez. Devam edilsin mi?', 'Sil', true);
          if (!ok) return;
          try {
            await Api.del('/hayvanlar/' + b.dataset.sil);
            bildir('Hayvan silindi.');
            await listele();
          } catch (hata) {
            bildir(hata.message, 'hata');
          }
        });
      });
    } catch (hata) {
      kutu.innerHTML = `<div class="bos-durum uyari-metin">${e(hata.message)}</div>`;
    }
  }

  await ciz();
};

/* Hayvan resmi: içindeki img[data-hayvan-resim] etiketlerini yetkili uçtan doldurur.
   <img src> Authorization başlığı taşıyamadığı için QR deseninde olduğu gibi
   fetch + blob kullanılır. Resim alınamazsa kutu sessizce kaldırılır. */
async function hayvanResimleriniYukle(kok) {
  if (!kok) return;
  const imgs = kok.querySelectorAll('img[data-hayvan-resim]');
  await Promise.all(Array.from(imgs).map(async (img) => {
    const id = img.getAttribute('data-hayvan-resim');
    const kutu = img.closest('.hayvan-resim-kutu');
    const kaldir = () => { if (kutu) kutu.remove(); else img.remove(); };
    try {
      const yanit = await fetch(API_KOK + '/hayvanlar/' + encodeURIComponent(id) + '/resim', {
        headers: { Authorization: 'Bearer ' + Oturum.token() }
      });
      if (!yanit.ok) { kaldir(); return; }
      const blob = await yanit.blob();
      if (!blob.type || blob.type.indexOf('image/') !== 0) { kaldir(); return; }
      const url = URL.createObjectURL(blob);
      img.addEventListener('load', () => URL.revokeObjectURL(url), { once: true });
      img.addEventListener('error', () => URL.revokeObjectURL(url), { once: true });
      img.src = url;
    } catch (e) {
      kaldir();
    }
  }));
}

/* Tür rozetleri: ana tür (Büyükbaş/Küçükbaş) + yeni tür detayı (Dana/Düve/İnek, Erkek/Dişi) */
function hayvanTurRozetleri(a) {
  const buyuk = a.type === 'BBAS';
  const turAd = buyuk ? 'Büyükbaş' : (a.type === 'KBAS' ? 'Küçükbaş' : 'Tür —');
  const detay = (a.tur_detay || '').toString().trim();
  return `<span class="rozet ${buyuk ? 'yesil' : 'turuncu'}">${e(turAd)}</span>` +
    (detay ? ` <span class="rozet gri">${e(detay)}</span>` : '');
}

/* Hisse Sat pencerelerinin üstündeki hayvan özet şeridi (resim varsa) */
function hayvanOzetSeridi(a, boyut) {
  const b = Number(boyut) || 72;
  const altParcalar = [
    a.breed,
    (a.kesim_sirasi !== null && a.kesim_sirasi !== undefined && a.kesim_sirasi !== '') ? 'Kesim sırası ' + a.kesim_sirasi : '',
    a.slaughterhouse
  ]
    .filter(x => x !== null && x !== undefined && String(x).trim() !== '')
    .map(x => e(String(x)));
  const alt = altParcalar.join(' · ');
  const resim = a.resim_var
    ? `<div class="hayvan-resim-kutu" style="flex:0 0 auto">
         <img data-hayvan-resim="${e(a.id)}" alt="${e(a.tag_no)} hayvan resmi"
           style="width:${b}px;height:${b}px;object-fit:cover;border-radius:10px;border:1px solid var(--cizgi,#e3e9e6);background:var(--zemin,#f4f7f5);display:block">
       </div>`
    : '';
  return `<div style="display:flex;gap:12px;align-items:center;margin:0 0 14px;padding:10px 12px;border:1px solid var(--cizgi,#e3e9e6);border-radius:12px;background:var(--beyaz,#fff)">
    ${resim}
    <div style="min-width:0;flex:1">
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
        <strong class="mono" style="font-size:1.02rem">${e(a.tag_no)}</strong>
        ${hayvanTurRozetleri(a)}
      </div>
      ${alt ? `<div class="soluk" style="margin-top:5px;font-size:.88rem">${alt}</div>` : ''}
    </div>
  </div>`;
}

async function hayvanDetay(id, yenile) {
  const arka = Modal.ac('Hayvan Detayı', yukleniyorKutu(), '', true);
  try {
    const { animal: a } = await Api.get('/hayvanlar/' + id);

    const hisseSatir = (a.hisseler || []).map(h => `
      <tr>
        <td class="mono">${h.share_no}</td>
        <td>${h.customer_id ? e(h.musteri_adi) : '<span class="soluk">Boş</span>'}</td>
        <td>${e(h.bolge || '—')}</td>
        <td class="sag">${Bicim.para(h.price)}</td>
        <td class="sag">${Bicim.para(h.paid_amount)}</td>
        <td class="sag">${h.customer_id ? Bicim.para(Math.max(0, Number(h.price || 0) - Number(h.paid_amount || 0))) : '—'}</td>
        <td>${h.customer_id ? odemeRozet(h.payment_status) : '—'}</td>
        <td class="sag">${h.customer_id || a.type === 'KBAS' || Number(a.share_count) === 1 ? '' : `<button class="dugme kucuk birincil" data-sat="${h.share_no}">Sat</button>`}</td>
      </tr>`).join('');

    arka.querySelector('.modal-govde').innerHTML = `
      ${hayvanOzetSeridi(a, 96)}
      <div class="form-izgara" style="margin-bottom:20px">
        <div class="alan"><label>Küpe No</label><div><strong class="mono">${e(a.tag_no)}</strong></div></div>
        <div class="alan"><label>Tür</label><div>${a.type === 'BBAS' ? 'Büyükbaş' : 'Küçükbaş'}${(a.tur_detay || '').toString().trim() ? ' · ' + e(a.tur_detay) : ''}</div></div>
        <div class="alan"><label>Hisse Sayısı</label><div>${a.share_count}</div></div>
        <div class="alan"><label>Hisse Fiyatı</label><div><strong>${Bicim.para(a.share_price)}</strong></div></div>
        <div class="alan"><label>Hayvan Toplam Fiyatı</label><div><strong>${Bicim.para(a.sale_price)}</strong></div></div>
        <div class="alan"><label>Dolu / Boş</label><div>${a.satilan_hisse} / ${a.bos_hisse}</div></div>
        <div class="alan"><label>Durum</label><div>${e(a.status)}</div></div>
      </div>
      <div class="kart">
        <div class="kart-baslik">Hisseler</div>
        <div class="tablo-sarmal"><table class="tablo">
          <thead><tr><th>No</th><th>Müşteri</th><th>Bölge</th>
            <th class="sag">Fiyat</th><th class="sag">Ödenen</th><th class="sag">Kalan</th><th>Ödeme</th><th></th>
          </tr></thead><tbody>${hisseSatir}</tbody></table></div>
      </div>`;

    hayvanResimleriniYukle(arka.querySelector('.modal-govde'));

    arka.querySelectorAll('[data-sat]').forEach(b => {
      b.addEventListener('click', () => hisseSatFormu(a, Number(b.dataset.sat), () => {
        Modal.kapat();
        if (yenile) yenile();
      }));
    });
  } catch (hata) {
    arka.querySelector('.modal-govde').innerHTML = `<p class="uyari-metin">${e(hata.message)}</p>`;
  }
}

async function hisseSatFormu(hayvan, hisseNo, tamam) {
  let musteriler = [];
  try { musteriler = (await Api.get('/musteriler', { boy: 200 })).items || []; } catch (e2) {}

  const secenek = trSirala(musteriler, 'name')
    .map(m => `<option value="${e(m.id)}">${e(m.name)} — ${Bicim.telefon(m.phone)}</option>`).join('');

  const arka = Modal.ac(`Hisse Sat — ${hayvan.tag_no} / ${hisseNo}. hisse`, `
    <form id="hs-form">
      ${hayvanOzetSeridi(hayvan, 64)}
      <div class="kpi-izgara" style="margin-bottom:16px">
        <div class="kpi"><div class="etiket">Hayvan Toplam Fiyatı</div><div class="deger">${Bicim.para(hayvan.sale_price || 0)}</div></div>
        <div class="kpi"><div class="etiket">Hisse Fiyatı</div><div class="deger">${Bicim.para(hayvan.share_price || 0)}</div></div>
        <div class="kpi risk"><div class="etiket">Kalan Ödeme</div><div class="deger" id="hs-kalan">${Bicim.para(Number(hayvan.share_price || 0))}</div></div>
      </div>
      <div class="form-izgara">
        <div class="alan tam"><label>Müşteri <span class="zorunlu">*</span></label>
          <select name="customer_id" required><option value="">— Seç —</option>${secenek}</select></div>
        <div class="alan"><label>Fiyat</label>
          <input name="price" type="number" step="0.01" value="${Number(hayvan.share_price || 0).toFixed(2)}">
          <span class="ipucu">Boş bırakılırsa hisse fiyatı kullanılır.</span></div>
        <div class="alan"><label>İlk Ödeme</label>
          <input name="paid_amount" type="number" step="0.01" value="0"></div>
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="hs-kaydet">Satışı Kaydet</button>`);

  hayvanResimleriniYukle(arka.querySelector('.modal-govde'));

  // Kalan ödeme canlı güncelle: fiyat - ödenen
  const kalanGoster = () => {
    const f = arka.querySelector('#hs-form');
    const fiyat = Number(f.price.value || hayvan.share_price || 0);
    const odenen = Number(f.paid_amount.value || 0);
    arka.querySelector('#hs-kalan').textContent = Bicim.para(Math.max(0, fiyat - odenen));
  };
  arka.querySelector('#hs-form').addEventListener('input', kalanGoster);

  arka.querySelector('#hs-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#hs-form');
    const govde = {
      share_no: hisseNo,
      customer_id: f.customer_id.value,
      price: f.price.value,
      paid_amount: f.paid_amount.value || 0
    };
    try {
      await Api.post(`/hayvanlar/${hayvan.id}/hisse-sat`, govde);
      Modal.kapat();
      bildir('Hisse satıldı.', null);
      if (tamam) tamam();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}

async function hayvanFormu(id, yenile) {
  let m = { type: 'BBAS', share_count: 7 };
  if (id) {
    try {
      const r = await Api.get('/hayvanlar/' + id);
      m = r.animal || m;
    } catch (hata) { bildir(hata.message, 'hata'); return; }
  }
  function turDetaySecenekleri(tip) {
    return tip === 'KBAS' ? ['Erkek', 'Dişi'] : ['Dana', 'Düve', 'İnek'];
  }
  const tdSecenekler = turDetaySecenekleri(m.type);
  const tdSecili = m.tur_detay || tdSecenekler[0];

  const arka = Modal.ac(id ? 'Hayvanı Düzenle' : 'Yeni Hayvan', `
    <form id="h-form">
      <div class="form-izgara">
        <div class="alan"><label>Tür <span class="zorunlu">*</span></label>
          <select name="type">
            <option value="BBAS"${m.type === 'BBAS' ? ' selected' : ''}>Büyükbaş (B.BAŞ)</option>
            <option value="KBAS"${m.type === 'KBAS' ? ' selected' : ''}>Küçükbaş (K.BAŞ)</option>
          </select></div>
        <div class="alan"><label>Tür Detayı</label>
          <select name="tur_detay">
            ${tdSecenekler.map(v => `<option value="${v}"${tdSecili === v ? ' selected' : ''}>${e(v)}</option>`).join('')}
          </select>
        </div>
        <div class="alan"><label>Küpe / Hayvan No <span class="zorunlu">*</span></label>
          <input name="tag_no" required value="${e(m.tag_no || '')}"></div>
        <div class="alan"><label>Irk</label><input name="breed" value="${e(m.breed || '')}"></div>
        <div class="alan"><label>Canlı Kilo (kg)</label>
          <input name="live_weight" type="number" step="0.01" value="${e(m.live_weight ?? '')}"></div>
        <div class="alan"><label>Kesimhane</label><input name="slaughterhouse" value="${e(m.slaughterhouse || '')}"></div>
        <div class="alan"><label>Kesim Sırası</label>
          <input name="kesim_sirasi" type="number" step="any" min="0" placeholder="Örn. 12" value="${e(m.kesim_sirasi ?? '')}"></div>
        <div class="alan"><label>Hayvan Resmi</label>
          <input type="file" name="resim" id="h-resim" accept="image/*">
          <img id="h-resim-onizle" src="" style="display:none;margin-top:6px;max-width:220px;max-height:220px;border:1px solid var(--kenar);border-radius:6px">
          <span class="ipucu">JPEG/PNG, opsiyonel.</span>
        </div>
        <div class="alan"><label>Alış Fiyatı</label>
          <input name="buy_price" type="number" step="0.01" value="${e(m.buy_price ?? 0)}"></div>
        <div class="alan"><label>Toplam Satış Fiyatı</label>
          <input name="sale_price" type="number" step="0.01" value="${e(m.sale_price ?? 0)}"></div>
        <div class="alan"><label>Hisse Sayısı</label>
          <input name="share_count" type="number" min="1" max="28" readonly style="background:#eef1f0;color:var(--metin-soluk)" value="${m.type === 'KBAS' ? 1 : 7}">
          <span class="ipucu">Büyükbaş 7, küçükbaş 1 hisse (sabit)</span></div>
        ${id ? `<div class="alan"><label>Durum</label>
          <select name="status">
            <option value="">— Değiştirme —</option>
            ${['Bekliyor', 'Kesimde', 'Kesildi', 'Hasta', 'Öldü'].map(s => `<option value="${s}"${m.status === s ? ' selected' : ''}>${s}</option>`).join('')}
          </select></div>` : ''}
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="h-kaydet">Kaydet</button>`);

  const resimInput = arka.querySelector('#h-resim');
  const resimOnizle = arka.querySelector('#h-resim-onizle');
  let resimBase64 = null;
  resimInput.addEventListener('change', ev => {
    const dosya = ev.target.files && ev.target.files[0];
    if (!dosya) { resimOnizle.style.display = 'none'; resimOnizle.src = ''; resimBase64 = null; return; }
    const oku = new FileReader();
    oku.onload = () => {
      const veri = oku.result;
      resimOnizle.src = veri;
      resimOnizle.style.display = '';
      resimBase64 = String(veri).split(',')[1];
    };
    oku.readAsDataURL(dosya);
  });

  const typeSelect = arka.querySelector('select[name="type"]');
  const turDetaySelect = arka.querySelector('select[name="tur_detay"]');
  function turDetayGuncelle() {
    const secenekler = turDetaySecenekleri(typeSelect.value);
    turDetaySelect.innerHTML = secenekler.map(v => `<option value="${v}">${e(v)}</option>`).join('');
    turDetaySelect.value = secenekler[0];
    arka.querySelector('[name="share_count"]').value = typeSelect.value === 'KBAS' ? '1' : '7';
  }
  typeSelect.addEventListener('change', turDetayGuncelle);

  arka.querySelector('#h-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#h-form');
    const govde = {
      type: f.type.value,
      tag_no: f.tag_no.value.trim(),
      breed: f.breed.value.trim(),
      live_weight: f.live_weight.value || null,
      share_count: Number(f.share_count.value || 7),
      buy_price: f.buy_price.value || 0,
      sale_price: f.sale_price.value || 0,
      slaughterhouse: f.slaughterhouse.value.trim()
    };
    govde.tur_detay = f.tur_detay.value.trim();
    if (f.age) govde.age = f.age.value.trim();
    govde.kesim_sirasi = f.kesim_sirasi && f.kesim_sirasi.value !== '' ? Number(f.kesim_sirasi.value) : null;
    if (resimBase64) govde.hayvan_resim = resimBase64;
    if (f.status && f.status.value) govde.status = f.status.value;
    try {
      if (id) await Api.put('/hayvanlar/' + id, govde);
      else await Api.post('/hayvanlar', govde);
      Modal.kapat();
      bildir('Hayvan kaydedildi.', null);
      if (yenile) yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}

/* ============================================================
   Yardımcı: debounce
   ============================================================ */
function debounce(fn, ms) {
  let t;
  return function (...args) {
    clearTimeout(t);
    t = setTimeout(() => fn.apply(this, args), ms);
  };
}
