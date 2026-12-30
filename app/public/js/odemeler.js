/* ============================================================
   ÇATI Kurban — ekran 5: Ödeme takibi, makbuz, ödeme formları
   Bağımlılık: core.js, views.js
   ============================================================ */
'use strict';

Gorunum.odemeler = async function (hedef) {
  let sonItems = [];

  function excelIndir() {
    const hucre = v => {
      let s = String(v ?? '');
      if (/^[=+\-@]/.test(s)) s = "'" + s;
      return '"' + s.replace(/"/g, '""') + '"';
    };
    const baslik = ['Tarih', 'Müşteri', 'Hisse', 'Tutar', 'Yöntem', 'Açıklama', 'Tahsil Eden'];
    const satirlar = sonItems.map(o => [
      o.paid_at_tr || o.paid_at || '', o.musteri || '', (o.tag_no || '') + (o.share_no ? ' / ' + o.share_no : ''),
      o.amount, o.method, o.description || '', o.tahsildar || '',
    ].map(hucre).join(','));
    const csv = '\ufeff' + [baslik.map(hucre).join(','), ...satirlar].join('\r\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'odeme-takibi.csv';
    a.click();
    URL.revokeObjectURL(a.href);
  }

  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Ödeme Takibi', `
      <p class="soluk" id="o-ozet" style="margin:2px 0 14px"></p>
      <div class="kart"><div id="o-liste">${yukleniyorKutu()}</div></div>`,
      `<span class="dugme-grup"><button type="button" class="dugme kucuk" id="o-excel">↓ Excel</button><button type="button" class="dugme birincil kucuk" id="o-yeni">+ Yeni Ödeme</button></span>`);

    await listele();

    hedef.querySelector('#o-yeni').addEventListener('click', () => odemeFormu(ciz));
    hedef.querySelector('#o-excel').addEventListener('click', excelIndir);
  }

  async function listele() {
    const kutu = hedef.querySelector('#o-liste');
    if (!kutu) return;
    kutu.innerHTML = yukleniyorKutu();
    try {
      const sonuc = await Api.get('/rapor/odeme-hareketleri', { boy: 200 });
      const items = sonuc.items || [];
      sonItems = items;
      const ozetEl = hedef.querySelector('#o-ozet');
      if (ozetEl) {
        const toplam = sonuc.meta && sonuc.meta.toplam_tahsilat != null
          ? Number(sonuc.meta.toplam_tahsilat)
          : items.reduce((t, o) => t + Number(o.amount || 0), 0);
        ozetEl.textContent = 'Toplam tahsilat: ' + Bicim.para2(toplam);
      }
      if (!items.length) {
        kutu.innerHTML = '<div class="bos-durum">Bu dönemde ödeme kaydı yok.</div>';
        return;
      }
      kutu.innerHTML = `<div class="tablo-sarmal"><table class="tablo">
        <thead><tr>
          <th>Tarih</th><th>Müşteri</th><th>Hisse</th>
          <th class="sag">Tutar</th><th>Yöntem</th><th>Tahsil Eden</th><th class="sag">Makbuz</th>
        </tr></thead><tbody>
        ${items.map(o => `<tr>
          <td>${Bicim.tarih(o.paid_at)}</td>
          <td><strong>${e(o.musteri || '—')}</strong></td>
          <td class="mono">${e(o.tag_no || '—')}${o.share_no ? ' / ' + o.share_no : ''}</td>
          <td class="sag"><strong>${Bicim.para2(o.amount)}</strong></td>
          <td>${e(o.method)}</td>
          <td>${e(o.tahsildar || '—')}</td>
          <td class="sag"><button class="dugme kucuk" data-makbuz="${e(o.id)}" title="Makbuz" aria-label="Makbuz">🧾</button></td>
        </tr>`).join('')}
        </tbody></table></div>`;

      kutu.querySelectorAll('[data-makbuz]').forEach(b => {
        b.addEventListener('click', () => makbuzGoster(b.dataset.makbuz, ciz));
      });
    } catch (hata) {
      kutu.innerHTML = `<div class="bos-durum uyari-metin">${e(hata.message)}</div>`;
    }
  }

  await ciz();
};

async function makbuzGoster(paymentId, yenile) {
  let m;
  try {
    m = (await Api.get('/odemeler/' + paymentId + '/makbuz')).makbuz;
  } catch (hata) {
    bildir(hata.message, 'hata');
    return;
  }

  const il = m.iletisim || {};
  const hv = m.hayvan || {};
  const ms = (etiket, deger, cls = '') =>
    `<div class="ms"><span class="et">${e(etiket)}</span><strong class="dg ${cls}">${deger}</strong></div>`;
  const bos = () => `<div class="ms bos"><span class="et">&nbsp;</span><strong class="dg">&nbsp;</strong></div>`;
  const tel = v => { const t = Bicim.telefon(v); return t ? e(t) : '—'; };
  const txt = v => (v === null || v === undefined || String(v).trim() === '') ? '—' : e(String(v));

  const gecmisSatir = (m.gecmis || []).map((g, i) =>
    `<div class="makbuz-gecmis-satir4">
      <span>${i + 1}. ödeme</span>
      <span>${e(Bicim.tarihSaat(g.paid_at))}</span>
      <span class="aciklama">${txt(g.description)}</span>
      <span class="tutar">${Bicim.para2(g.amount)}</span>
    </div>`
  ).join('');

  const arka = Modal.ac('Makbuz Önizleme', `
    <div class="makbuz-kart">
      <div class="makbuz-baslik">ÇATI Kurban Organizasyonu — Tahsilat Makbuzu</div>
      <div class="makbuz-izgara">
        <div class="makbuz-sutun">
          ${ms('Müşteri:', txt(m.musteri))}
          ${bos()}
          ${bos()}
          ${ms('Bu ödeme:', Bicim.para2(m.odeme.amount), 'yesil')}
          ${ms('Adres', txt(il.adres))}
          ${ms('Hisse toplamı:', Bicim.para2(m.hisse.price))}
          ${ms('Toplam ödenen:', Bicim.para2(m.toplam_odenen_after))}
          ${ms('Kalan:', Bicim.para2(m.kalan_after), 'kirmizi')}
          ${ms('Yöntem:', txt(m.odeme.method))}
          ${ms('Açıklama:', txt(m.odeme.description))}
          ${ms('Tahsil Eden:', txt(m.odeme.tahsildar))}
          ${ms('Vekalet:', e(il.vekalet ? 'Evet' : 'Hayır'))}
        </div>
        <div class="makbuz-sutun">
          ${ms('Tarih:', e(Bicim.tarih(m.odeme.paid_at)))}
          ${ms('Makbuz No', txt(m.odeme.receipt_no))}
          ${bos()}
          ${bos()}
          ${ms('Tel1', tel(il.telefon))}
          ${ms('Tel2', tel(il.phone2))}
          ${ms('Referans', txt(il.referans))}
          ${ms('Küpe No', txt(m.hisse.tag_no))}
          ${ms('Büyük Baş', txt(hv.bbas_turu))}
          ${ms('Küçük Baş', txt(hv.kbas_turu))}
          ${ms('Kesim Sıra', txt(hv.kesim_sirasi))}
          ${ms('Hisse', e('#' + (m.hisse.share_no ?? '—')))}
        </div>
      </div>
      <div class="makbuz-gecmis-baslik">Ödeme Geçmişi</div>
      ${gecmisSatir || '<div class="soluk">Kayıt yok</div>'}
    </div>`,
    `<button type="button" class="dugme" data-kapat>Kapat</button><button type="button" class="dugme" id="mak-duzelt">Düzelt</button><button type="button" class="dugme birincil" id="mak-yazdir">🖨 Yazdır / PDF Kaydet</button>`);

  arka.querySelector('#mak-duzelt').addEventListener('click', () => {
    Modal.kapat();
    odemeDuzeltFormu(paymentId, m, yenile);
  });
  arka.querySelector('#mak-yazdir').addEventListener('click', () => makbuzYazdir(m));
}

function makbuzYazdir(m, pencere) {
  if (!pencere || pencere.closed) {
    pencere = window.open('', '_blank');
  }
  if (!pencere) {
    bildir('Açılır pencere engellendi; tarayıcı izinlerini kontrol edin.', 'uyari');
    return;
  }
  const il = m.iletisim || {};
  const hv = m.hayvan || {};
  const txt = v => (v === null || v === undefined || String(v).trim() === '') ? '—' : e(String(v));
  const tel = v => { const t = Bicim.telefon(v); return t ? e(t) : '—'; };
  const ms = (etiket, deger, cls = '') =>
    `<div style="display:flex;justify-content:space-between;gap:10px;padding:3px 0"><span style="color:#555">${e(etiket)}</span><strong style="text-align:right;${cls}">${deger}</strong></div>`;
  const bos = () => `<div style="min-height:20px"></div>`;

  const gecmis = (m.gecmis || []).map((g, i) =>
    `<div style="display:grid;grid-template-columns:72px 132px 1fr auto;gap:10px;padding:3px 0;font-size:13px">
      <span>${i + 1}. ödeme</span>
      <span>${e(Bicim.tarihSaat(g.paid_at))}</span>
      <span>${txt(g.description)}</span>
      <strong style="text-align:right;white-space:nowrap">${Bicim.para2(g.amount)}</strong>
    </div>`
  ).join('') || '<div style="color:#777;font-size:13px">Kayıt yok</div>';

  const html = '<!DOCTYPE html><html lang="tr"><head><meta charset="utf-8"><title>Ödeme Makbuzu</title>'
    + '<style>'
    + 'body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;margin:24px;color:#111}'
    + '.kart{border:1px dashed #999;border-radius:14px;padding:18px;max-width:760px;margin:0 auto}'
    + '.baslik{text-align:center;font-size:15px;font-weight:700;margin:0 0 14px}'
    + '.izgara{display:grid;grid-template-columns:1.15fr 1fr;gap:4px 28px;font-size:13.5px}'
    + '.gecmis-baslik{margin-top:14px;border-top:1px solid #ccc;padding-top:10px;font-weight:700;font-size:13.5px;margin-bottom:6px}'
    + '@media print{body{margin:10px}.kart{max-width:none}}'
    + '@media (max-width:640px){.izgara{grid-template-columns:1fr}}'
    + '</style></head><body>'
    + '<div class="kart">'
    + '<div class="baslik">ÇATI Kurban Organizasyonu — Tahsilat Makbuzu</div>'
    + '<div class="izgara">'
    + '  <div>'
    + ms('Müşteri:', txt(m.musteri))
    + bos() + bos()
    + ms('Bu ödeme:', Bicim.para2(m.odeme.amount), 'color:#0f6b57')
    + ms('Adres', txt(il.adres))
    + ms('Hisse toplamı:', Bicim.para2(m.hisse.price))
    + ms('Toplam ödenen:', Bicim.para2(m.toplam_odenen_after))
    + ms('Kalan:', Bicim.para2(m.kalan_after), 'color:#b42318')
    + ms('Yöntem:', txt(m.odeme.method))
    + ms('Açıklama:', txt(m.odeme.description))
    + ms('Tahsil Eden:', txt(m.odeme.tahsildar))
    + ms('Vekalet:', e(il.vekalet ? 'Evet' : 'Hayır'))
    + '  </div>'
    + '  <div>'
    + ms('Tarih:', e(Bicim.tarih(m.odeme.paid_at)))
    + ms('Makbuz No', txt(m.odeme.receipt_no))
    + bos() + bos()
    + ms('Tel1', tel(il.telefon))
    + ms('Tel2', tel(il.phone2))
    + ms('Referans', txt(il.referans))
    + ms('Küpe No', txt(m.hisse.tag_no))
    + ms('Büyük Baş', txt(hv.bbas_turu))
    + ms('Küçük Baş', txt(hv.kbas_turu))
    + ms('Kesim Sıra', txt(hv.kesim_sirasi))
    + ms('Hisse', e('#' + (m.hisse.share_no ?? '—')))
    + '  </div>'
    + '</div>'
    + '<div class="gecmis-baslik">Ödeme Geçmişi</div>'
    + '<div>' + gecmis + '</div>'
    + '</div><script>setTimeout(function(){window.print();},150);<\/script></body></html>';
  pencere.document.open();
  pencere.document.write(html);
  pencere.document.close();
  pencere.focus();
}

function odemeDuzeltFormu(paymentId, m, yenile) {
  const arka = Modal.ac('Ödemeyi Düzelt', `
    <form id="od-form">
      <div class="form-izgara">
        <div class="alan"><label>Tutar (₺) <span class="zorunlu">*</span></label>
          <input name="amount" type="number" step="0.01" min="0.01" required value="${e(m.odeme.amount)}"></div>
        <div class="alan"><label>Yöntem</label>
          <select name="method">
            ${['Nakit', 'Havale', 'EFT', 'KrediKarti', 'Diger'].map(y => `<option${y === m.odeme.method ? ' selected' : ''}>${y}</option>`).join('')}
          </select></div>
        <div class="alan tam"><label>Açıklama</label><input name="description" maxlength="255" value="${e(m.odeme.description || '')}"></div>
      </div>
      <p class="ipucu" style="margin-top:12px">
        Düzeltme hisse bakiyesini ve muhasebe gelirini de günceller; makbuz yeniden basılabilir.
      </p>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button><button type="button" class="dugme birincil" id="od-kaydet">Kaydet</button>`);

  arka.querySelector('#od-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#od-form');
    const dugme = arka.querySelector('#od-kaydet');
    dugme.disabled = true;
    try {
      await Api.put('/odemeler/' + paymentId, {
        amount: Number(f.amount.value),
        method: f.method.value,
        description: f.description.value.trim()
      });
      Modal.kapat();
      bildir('Ödeme düzeltildi.');
      if (typeof yenile === 'function') await yenile();
      makbuzGoster(paymentId, yenile);
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
      dugme.disabled = false;
    }
  });
}

function hisseKalan(h) {
  if (h.kalan !== undefined && h.kalan !== null) return Number(h.kalan);
  return Math.max(0, Number(h.price || 0) - Number(h.paid_amount || 0));
}

async function odemeFormu(yenile) {
  let hisseler = [];
  try {
    // Borçlu listesi: yalnız kalan bakiyesi olan hisseler gelir
    hisseler = (await Api.get('/rapor/borclular', { boy: 200 })).items || [];
  } catch (e2) {}

  const bekleyen = hisseler.filter(h => h.musteri && hisseKalan(h) > 0.01);

  if (!bekleyen.length) {
    bildir('Ödeme bekleyen hisse yok.', 'uyari');
    return;
  }

  const secenek = bekleyen.map(h =>
    `<option value="${e(h.id)}">${e(h.musteri)} — ${e(h.tag_no)} / ${h.share_no} · kalan ${Bicim.para2(hisseKalan(h))}</option>`
  ).join('');

  const arka = Modal.ac('Yeni Ödeme', `
    <form id="o-form">
      <div class="form-izgara">
        <div class="alan tam"><label>Hisse <span class="zorunlu">*</span></label>
          <select name="share_id" required><option value="">— Seç —</option>${secenek}</select></div>
        <div class="alan tam"><div id="o-kalan" class="ipucu" style="margin:0"></div></div>
        <div class="alan"><label>Tutar <span class="zorunlu">*</span></label>
          <input name="amount" type="number" step="0.01" min="0.01" required></div>
        <div class="alan"><label>Yöntem</label>
          <select name="method">
            <option>Nakit</option><option>Havale</option><option>EFT</option>
            <option>KrediKarti</option><option>Diger</option>
          </select></div>
        <div class="alan tam"><label>Açıklama</label><input name="description" maxlength="255"></div>
      </div>
      <p class="ipucu" style="margin-top:12px">
        Ödeme kaydedildiğinde hissenin ödenen tutarı ve muhasebe geliri otomatik güncellenir.
      </p>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="o-kaydet">Kaydet</button>`);

  const form = arka.querySelector('#o-form');

  function secimiYansit() {
    const h = bekleyen.find(x => x.id === form.share_id.value);
    const kutu = arka.querySelector('#o-kalan');
    if (!h) {
      kutu.textContent = '';
      form.amount.value = '';
      return;
    }
    const kalan = hisseKalan(h);
    kutu.textContent = `Kalan bakiye: ${Bicim.para2(kalan)} · Ödenen: ${Bicim.para2(h.paid_amount)} / ${Bicim.para2(h.price)}`;
    form.amount.max = kalan.toFixed(2);
    form.amount.value = kalan.toFixed(2);
    form.amount.focus();
  }

  form.share_id.addEventListener('change', secimiYansit);
  secimiYansit();

  arka.querySelector('#o-kaydet').addEventListener('click', async () => {
    const h = bekleyen.find(x => x.id === form.share_id.value);
    if (!h) { bildir('Hisse seçin.', 'hata'); return; }

    const tutar = Number(form.amount.value);
    if (!(tutar > 0)) { bildir('Geçerli bir tutar girin.', 'hata'); return; }

    const dugme = arka.querySelector('#o-kaydet');
    dugme.disabled = true;
    try {
      const sonuc = await Api.post('/dagitim/' + encodeURIComponent(h.id) + '/odeme', {
        amount: tutar,
        method: form.method.value,
        description: form.description.value.trim()
      });
      const s = sonuc.share || {};
      bildir(`Ödeme kaydedildi: ${h.musteri} — ${h.tag_no} / ${h.share_no}. Kalan: ${Bicim.para2(s.kalan)}`);
      Modal.kapat();
      if (typeof yenile === 'function') await yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      dugme.disabled = false;
    }
  });
}
