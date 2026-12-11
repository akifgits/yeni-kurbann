/* ============================================================
   ÇATI Kurban — ekranlar 4-7: Hisseler, Ödemeler, Kesim, Dağıtım
   ============================================================ */
'use strict';

/* ============================================================
   4) HİSSELER
   ============================================================ */
Gorunum.hisseler = async function (hedef) {
  let asamaFiltre = '';

  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Hisseler', `
      <div class="kart">
        <div class="arac-cubugu">
          <select id="hs-asama">
            <option value="">Tüm aşamalar</option>
            ${ASAMALAR.map(([k, ad]) => `<option value="${k}">${ad}</option>`).join('')}
          </select>
          <div class="sag"><span class="soluk kucuk-yazi" id="hs-adet"></span></div>
        </div>
        <div id="hs-liste">${yukleniyorKutu()}</div>
      </div>`);

    if (asamaFiltre) hedef.querySelector('#hs-asama').value = asamaFiltre;
    await listele();

    hedef.querySelector('#hs-asama').addEventListener('change', ev => {
      asamaFiltre = ev.target.value;
      listele();
    });
  }

  async function listele() {
    const kutu = hedef.querySelector('#hs-liste');
    if (!kutu) return;
    kutu.innerHTML = yukleniyorKutu();
    try {
      const sonuc = await Api.get('/dagitim', { asama: asamaFiltre, boy: 200 });
      const items = sonuc.items || [];
      const adet = hedef.querySelector('#hs-adet');
      if (adet) adet.textContent = (sonuc.meta ? sonuc.meta.toplam : items.length) + ' hisse';

      if (!items.length) {
        kutu.innerHTML = '<div class="bos-durum">Satılmış hisse yok.</div>';
        return;
      }

      kutu.innerHTML = `<div class="tablo-sarmal"><table class="tablo">
        <thead><tr>
          <th>Hayvan</th><th>Hisse</th><th>Müşteri</th><th>Bölge</th>
          <th class="sag">Fiyat</th><th>Ödeme</th><th>Aşama</th><th class="sag">İşlem</th>
        </tr></thead><tbody>
        ${items.map(h => `<tr>
          <td class="mono">${e(h.tag_no)}</td>
          <td>${h.share_no}</td>
          <td>${e(h.musteri || '—')}</td>
          <td>${e(h.bolge || '—')}</td>
          <td class="sag">${Bicim.para(h.price)}</td>
          <td>${odemeRozet(h.payment_status)}</td>
          <td>${asamaEtiket(h.stage)}</td>
          <td class="sag">
            <button class="dugme kucuk" data-etiket="${e(h.id)}">Etiket</button>
          </td>
        </tr>`).join('')}
        </tbody></table></div>`;

      kutu.querySelectorAll('[data-etiket]').forEach(b => {
        b.addEventListener('click', () => etiketGoster(b.dataset.etiket));
      });
    } catch (hata) {
      kutu.innerHTML = `<div class="bos-durum uyari-metin">${e(hata.message)}</div>`;
    }
  }

  await ciz();
};

/* Etiket görüntüle (girişli; QR gömülü) */
async function etiketGoster(hisseId) {
  const arka = Modal.ac('Kurban Etiketi', yukleniyorKutu());
  try {
    const { etiket: t } = await Api.get('/etiket/' + hisseId);
    const token = Oturum.token();
    const qrUrl = API_KOK + '/etiket/' + hisseId + '/qr';

    // QR'ı oturum jetonuyla çek (görsel isteği jeton taşıyamaz → fetch + blob)
    let qrData = '';
    try {
      const yanit = await fetch(qrUrl, { headers: { 'Authorization': 'Bearer ' + token } });
      if (yanit.ok) qrData = 'data:image/svg+xml;base64,' + btoa(unescape(encodeURIComponent(await yanit.text())));
    } catch (e2) { /* QR alınamazsa etiket yine gösterilir */ }

    arka.querySelector('.modal-govde').innerHTML = `
      <div style="text-align:center;border:2px solid #111;border-radius:12px;padding:16px">
        <div style="font-size:12px;letter-spacing:.1em;text-transform:uppercase;color:#64756f">ÇATI Kurban</div>
        <div style="font-size:26px;font-weight:700;margin:6px 0" class="mono">${e(t.tag_no)} / ${t.hisse_no}. hisse</div>
        <div style="color:#64756f">${e(t.tur)}</div>
        <div style="margin:14px 0">${asamaSerit(t.asama)}</div>
        <div style="text-align:left;display:grid;grid-template-columns:auto 1fr;gap:6px 14px;font-size:13px;margin:14px 0">
          <span style="color:#64756f">Kesimhane</span><strong>${e(t.kesimhane || '—')}</strong>
          <span style="color:#64756f">Bölge</span><strong>${e(t.bolge || '—')}</strong>
          <span style="color:#64756f">Alıcı</span><strong>${e(t.alici || '—')}</strong>
          <span style="color:#64756f">Telefon</span><strong>${Bicim.telefon(t.telefon)}</strong>
          <span style="color:#64756f">Adres</span><strong>${e(t.adres || '—')}</strong>
        </div>
        ${qrData ? `<img src="${qrData}" alt="Etiket QR" style="width:180px;height:180px">` : '<div class="soluk">QR yüklenemedi</div>'}
        <div style="font-size:11px;color:#64756f;margin-top:8px">
          Bu etiket dağıtım ekibi içindir. TC ve tutar bilgisi içermez.
        </div>
      </div>`;
  } catch (hata) {
    arka.querySelector('.modal-govde').innerHTML = `<p class="uyari-metin">${e(hata.message)}</p>`;
  }
}

/* ============================================================
   5) ÖDEME TAKİBİ
   ============================================================ */
Gorunum.odemeler = async function (hedef) {
  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Ödeme Takibi', `
      <div class="kart">
        <div class="arac-cubugu">
          <div class="sag">
            <button class="dugme birincil" id="o-yeni">+ Yeni Ödeme</button>
          </div>
        </div>
        <div id="o-liste">${yukleniyorKutu()}</div>
      </div>`);

    await listele();

    hedef.querySelector('#o-yeni').addEventListener('click', () => odemeFormu(ciz));
  }

  async function listele() {
    const kutu = hedef.querySelector('#o-liste');
    if (!kutu) return;
    kutu.innerHTML = yukleniyorKutu();
    try {
      const sonuc = await Api.get('/rapor/odeme-hareketleri', { boy: 100 });
      const items = sonuc.items || [];
      if (!items.length) {
        kutu.innerHTML = '<div class="bos-durum">Bu dönemde ödeme kaydı yok.</div>';
        return;
      }
      kutu.innerHTML = `<div class="tablo-sarmal"><table class="tablo">
        <thead><tr>
          <th>Tarih / Saat</th><th>Müşteri</th><th>Hayvan</th><th>Bölge</th>
          <th class="sag">Tutar</th><th>Yöntem</th><th>Açıklama</th>
        </tr></thead><tbody>
        ${items.map(o => `<tr>
          <td>${Bicim.tarihSaat(o.paid_at)}</td>
          <td>${e(o.musteri || '—')}</td>
          <td class="mono">${e(o.tag_no || '—')}${o.share_no ? ' / ' + o.share_no : ''}</td>
          <td>${e(o.bolge || '—')}</td>
          <td class="sag"><strong>${Bicim.para2(o.amount)}</strong></td>
          <td>${e(o.method)}</td>
          <td class="soluk">${e(o.description || '—')}</td>
        </tr>`).join('')}
        </tbody></table></div>`;
    } catch (hata) {
      kutu.innerHTML = `<div class="bos-durum uyari-metin">${e(hata.message)}</div>`;
    }
  }

  await ciz();
};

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

/* ============================================================
   6) KESİM PLANLAMA
   ============================================================ */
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

async function kesimFormu(yenile) {
  let hayvanlar = [];
  try { hayvanlar = (await Api.get('/hayvanlar', { boy: 300 })).items || []; } catch (e2) {}

  const liste = hayvanlar.map(h => `
    <label>
      <input type="checkbox" name="animal_ids" value="${e(h.id)}">
      <span class="mono">${e(h.tag_no)}</span>
      <span class="soluk">${h.type === 'BBAS' ? 'B.BAŞ' : 'K.BAŞ'}${h.status !== 'Bekliyor' ? ' · ' + e(h.status) : ''}</span>
    </label>`).join('');

  const arka = Modal.ac('Yeni Kesim Planı', `
    <form id="k-form">
      <div class="form-izgara">
        <div class="alan"><label>Tarih <span class="zorunlu">*</span></label>
          <input name="planned_date" type="date" value="${Bicim.bugun()}" required></div>
        <div class="alan"><label>Saat</label><input name="planned_time" type="time"></div>
        <div class="alan"><label>Mezbaha <span class="zorunlu">*</span></label>
          <input name="slaughterhouse" required></div>
        <div class="alan"><label>Personel</label><input name="staff"></div>
        <div class="alan tam"><label>Hayvanlar <span class="zorunlu">*</span></label>
          <div class="liste-kutu">${liste || '<div class="bos-durum">Hayvan yok</div>'}</div>
        </div>
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="k-kaydet">Planla</button>`);

  arka.querySelector('#k-kaydet').addEventListener('click', async () => {
    const f = arka.querySelector('#k-form');
    const secili = [...f.querySelectorAll('input[name="animal_ids"]:checked')].map(x => x.value);
    const govde = {
      planned_date: f.planned_date.value,
      planned_time: f.planned_time.value || null,
      slaughterhouse: f.slaughterhouse.value.trim(),
      staff: f.staff.value.trim(),
      animal_ids: secili
    };
    try {
      await Api.post('/kesim-planlari', govde);
      Modal.kapat();
      bildir('Kesim planı oluşturuldu.', null);
      if (yenile) yenile();
    } catch (hata) {
      bildir(hata.message, 'hata');
      alanHatalariGoster(arka, hata.alanlar);
    }
  });
}

/* ============================================================
   7) ET DAĞITIMI
   ============================================================ */
Gorunum.dagitim = async function (hedef) {
  let asamaFiltre = '';

  async function ciz() {
    hedef.innerHTML = sayfaKabuk('Et Dağıtımı', `
      <div class="kart">
        <div class="arac-cubugu">
          <select id="d-asama">
            <option value="">Tüm aşamalar</option>
            ${ASAMALAR.map(([k, ad]) => `<option value="${k}">${ad}</option>`).join('')}
          </select>
          <div class="sag"><span class="soluk kucuk-yazi" id="d-adet"></span></div>
        </div>
        <div id="d-liste">${yukleniyorKutu()}</div>
      </div>`);

    if (asamaFiltre) hedef.querySelector('#d-asama').value = asamaFiltre;
    await listele();

    hedef.querySelector('#d-asama').addEventListener('change', ev => {
      asamaFiltre = ev.target.value;
      listele();
    });
  }

  async function listele() {
    const kutu = hedef.querySelector('#d-liste');
    if (!kutu) return;
    kutu.innerHTML = yukleniyorKutu();
    try {
      const sonuc = await Api.get('/dagitim', { asama: asamaFiltre, boy: 200 });
      const items = sonuc.items || [];
      const adet = hedef.querySelector('#d-adet');
      if (adet) adet.textContent = (sonuc.meta ? sonuc.meta.toplam : items.length) + ' hisse';

      if (!items.length) {
        kutu.innerHTML = '<div class="bos-durum">Dağıtılacak hisse yok.</div>';
        return;
      }

      kutu.innerHTML = `<div class="tablo-sarmal"><table class="tablo">
        <thead><tr>
          <th>Müşteri</th><th>Bölge</th><th>Hayvan</th>
          <th>Aşama</th><th>Teslim Alan</th><th class="sag">İşlem</th>
        </tr></thead><tbody>
        ${items.map(h => `<tr>
          <td><strong>${e(h.musteri)}</strong><div class="soluk kucuk-yazi">${Bicim.telefon(h.telefon)}</div></td>
          <td>${e(h.bolge || '—')}</td>
          <td class="mono">${e(h.tag_no)} / ${h.share_no}</td>
          <td>${asamaEtiket(h.stage)}</td>
          <td>${h.teslim_alan ? e(h.teslim_alan) + '<div class="soluk kucuk-yazi">' + Bicim.tarihSaat(h.delivered_at) + '</div>' : '<span class="soluk">—</span>'}</td>
          <td class="sag">
            ${h.stage === 'TeslimEdildi'
              ? '<span class="rozet yesil">Tamam</span>'
              : `<div class="dugme-grup" style="justify-content:flex-end">
                   <button class="dugme kucuk" data-ilerle="${e(h.id)}">İlerlet</button>
                   <button class="dugme kucuk birincil" data-teslim="${e(h.id)}" data-musteri="${e(h.musteri || '')}">Teslim Et</button>
                 </div>`}
          </td>
        </tr>`).join('')}
        </tbody></table></div>`;

      kutu.querySelectorAll('[data-ilerle]').forEach(b => {
        b.addEventListener('click', () => asamaSec(b.dataset.ilerle, listele));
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
