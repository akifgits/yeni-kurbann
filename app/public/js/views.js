/* ============================================================
   ÇATI Kurban — ekranlar (11 modül)
   Her modül: render(hedef) + yardımcı işlemler.
   ============================================================ */
'use strict';

const Gorunum = {};

/* Ortak: sayfa başlığı + içerik kabuğu */
function sayfaKabuk(baslik, icerikHtml, sagDugmeler) {
  return `
    <div class="sayfa">
      <div class="sayfa-baslik">
        <h1>${e(baslik)}</h1>
        <div class="dugme-grup">${sagDugmeler || ''}</div>
      </div>
      ${icerikHtml}
    </div>`;
}

function yukleniyorKutu() {
  return '<div class="kart"><div class="yukleniyor">Yükleniyor…</div></div>';
}

function bosKutu(mesaj) {
  return `<div class="kart"><div class="bos-durum">${e(mesaj)}</div></div>`;
}

/* Rozet yardımcıları */
function odemeRozet(durum) {
  const m = { Bekliyor: 'kirmizi', Kismi: 'turuncu', Odendi: 'yesil' };
  const t = { Bekliyor: 'Bekliyor', Kismi: 'Kısmi', Odendi: 'Ödendi' };
  return `<span class="rozet ${m[durum] || 'gri'}">${t[durum] || e(durum)}</span>`;
}

function hisseDurumRozet(s) {
  if (!s || s.customer_id === null || s.customer_id === undefined) {
    return '<span class="rozet gri">Boş</span>';
  }
  return odemeRozet(s.payment_status);
}

const ASAMALAR = [
  ['Kesimhane', 'Kesimhane'],
  ['Parcalama', 'Parçalama'],
  ['Paketleme', 'Paketleme'],
  ['KesimhanedenTeslim', 'Kesimhaneden Teslim'],
  ['DagitimBolgesineVerildi', 'Dağıtıma Verildi'],
  ['SurucuAldi', 'Sürücü Aldı'],
  ['TeslimEdildi', 'Teslim Edildi']
];

function asamaSerit(mevcut) {
  const idx = ASAMALAR.findIndex(a => a[0] === mevcut);
  return '<div class="asama-serit">' + ASAMALAR.map(([k, ad], i) => {
    const sinif = i < idx ? 'tamam' : (i === idx ? 'simdi' : '');
    return `<div class="asama ${sinif}">${e(ad)}</div>`;
  }).join('') + '</div>';
}

/* ============================================================
   1) GENEL BAKIŞ
   ============================================================ */
Gorunum.panel = async function (hedef) {
  hedef.innerHTML = sayfaKabuk('Genel Bakış', yukleniyorKutu());

  try {
    const [ozet, bölgeler, sira] = await Promise.all([
      Api.get('/rapor/ozet'),
      Api.get('/rapor/bolgeler'),
      Api.get('/yapilacaklar').catch(() => null)
    ]);

    const k = ozet.kpi || {};
    const d = ozet.period || {};

    const kpiHtml = `
      <div class="kpi-izgara">
        <div class="kpi"><div class="etiket">Büyükbaş</div><div class="deger">${k.buyukbas || 0}</div></div>
        <div class="kpi"><div class="etiket">Küçükbaş</div><div class="deger">${k.kucukbas || 0}</div></div>
        <div class="kpi vurgu"><div class="etiket">Satılan Hisse</div><div class="deger">${k.satilan_hisse || 0}</div></div>
        <div class="kpi"><div class="etiket">Boş Hisse</div><div class="deger">${k.bos_hisse || 0}</div></div>
        <div class="kpi vurgu"><div class="etiket">Tahsilat</div><div class="deger">${Bicim.para(k.tahsilat)}</div></div>
        <div class="kpi risk"><div class="etiket">Bekleyen</div><div class="deger">${Bicim.para(k.bekleyen)}</div></div>
        <div class="kpi"><div class="etiket">Teslim Edilen</div><div class="deger">${k.teslim_edilen || 0}</div></div>
        <div class="kpi"><div class="etiket">Müşteri</div><div class="deger">${k.musteri || 0}</div></div>
      </div>`;

    const bolgeSatir = (bölgeler.items || []).map(b => `      <tr>
        <td>${e(b.name)}</td>
        <td class="sag">${b.musteri || 0}</td>
        <td class="sag">${b.hisse || 0}</td>
        <td class="sag">${Bicim.para(b.toplam)}</td>
        <td class="sag">${Bicim.para(b.odenen)}</td>
        <td class="sag ${Number(b.kalan) > 0 ? 'uyari-metin' : ''}">${Bicim.para(b.kalan)}</td>
      </tr>`).join('');

    const sonSatir = (ozet.son_islemler || []).map(s => `
      <tr>
        <td>${Bicim.tarih(s.sale_date)}</td>
        <td>${e(s.musteri)}</td>
        <td class="mono">${e(s.tag_no)} / ${s.share_no}</td>
        <td>${e(s.bolge || '—')}</td>
        <td class="sag">${Bicim.para(s.price)}</td>
        <td>${asamaEtiket(s.stage)}</td>
      </tr>`).join('');

    const siraHtml = (sira && sira.ozet && sira.ozet.acik > 0)
      ? `<div class="kart"><div class="kart-govde">
           <div class="dugme-grup" style="justify-content:space-between">
             <div><strong>Sırada sende:</strong> ${sira.ozet.acik} madde açık
               <span class="soluk kucuk-yazi">· ${sira.ozet.biten}/${sira.ozet.toplam} tamamlandı</span></div>
             <button class="dugme kucuk" id="gb-sira">Listeyi aç</button>
           </div>
         </div></div>`
      : '';

    hedef.innerHTML = sayfaKabuk(
      'Genel Bakış',
      siraHtml + kpiHtml + `
      <div class="kart">
        <div class="kart-baslik">Bölgeye Göre Satış <span class="sag"></span></div>
        <div class="tablo-sarmal">${bolgeSatir
          ? `<table class="tablo"><thead><tr>
               <th>Bölge</th><th class="sag">Müşteri</th><th class="sag">Hisse</th>
               <th class="sag">Toplam</th><th class="sag">Ödenen</th><th class="sag">Kalan</th>
             </tr></thead><tbody>${bolgeSatir}</tbody></table>`
          : '<div class="bos-durum">Bu dönemde satış yok.</div>'}</div>
      </div>
      <div class="kart">
        <div class="kart-baslik">Son İşlemler</div>
        <div class="tablo-sarmal">${sonSatir
          ? `<table class="tablo"><thead><tr>
               <th>Tarih</th><th>Müşteri</th><th>Hayvan</th><th>Bölge</th>
               <th class="sag">Tutar</th><th>Aşama</th>
             </tr></thead><tbody>${sonSatir}</tbody></table>`
          : '<div class="bos-durum">Henüz işlem yok.</div>'}</div>
      </div>`,
      `<span class="rozet-donem">${e(d.name || '—')}</span>`
    );

    const siraDugme = hedef.querySelector('#gb-sira');
    if (siraDugme) {
      siraDugme.addEventListener('click', () => Uygulama.sayfaAc('yapilacaklar'));
    }
  } catch (hata) {
    hedef.innerHTML = sayfaKabuk('Genel Bakış', bosKutu(hata.message));
  }
};

function asamaEtiket(kod) {
  const m = ASAMALAR.find(a => a[0] === kod);
  return `<span class="rozet ${kod === 'TeslimEdildi' ? 'yesil' : 'mavi'}">${e(m ? m[1] : kod)}</span>`;
}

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
        <td class="sag">${h.customer_id ? '' : `<button class="dugme kucuk birincil" data-sat="${h.share_no}">Sat</button>`}</td>
      </tr>`).join('');

    arka.querySelector('.modal-govde').innerHTML = `
      <div class="form-izgara" style="margin-bottom:20px">
        <div class="alan"><label>Küpe No</label><div><strong class="mono">${e(a.tag_no)}</strong></div></div>
        <div class="alan"><label>Tür</label><div>${a.type === 'BBAS' ? 'Büyükbaş' : 'Küçükbaş'}</div></div>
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
  const arka = Modal.ac(id ? 'Hayvanı Düzenle' : 'Yeni Hayvan', `
    <form id="h-form">
      <div class="form-izgara">
        <div class="alan"><label>Tür <span class="zorunlu">*</span></label>
          <select name="type">
            <option value="BBAS"${m.type === 'BBAS' ? ' selected' : ''}>Büyükbaş (B.BAŞ)</option>
            <option value="KBAS"${m.type === 'KBAS' ? ' selected' : ''}>Küçükbaş (K.BAŞ)</option>
          </select></div>
        <div class="alan"><label>Küpe / Hayvan No <span class="zorunlu">*</span></label>
          <input name="tag_no" required value="${e(m.tag_no || '')}"></div>
        <div class="alan"><label>Irk</label><input name="breed" value="${e(m.breed || '')}"></div>
        <div class="alan"><label>Canlı Kilo (kg)</label>
          <input name="live_weight" type="number" step="0.01" value="${e(m.live_weight ?? '')}"></div>
        <div class="alan"><label>Kesimhane</label><input name="slaughterhouse" value="${e(m.slaughterhouse || '')}"></div>
        <div class="alan"><label>Kesim Sırası</label>
          <input name="kesim_sirasi" type="number" step="any" min="0" placeholder="Örn. 12" value="${e(m.kesim_sirasi ?? '')}"></div>
        <div class="alan"><label>Alış Fiyatı</label>
          <input name="buy_price" type="number" step="0.01" value="${e(m.buy_price ?? 0)}"></div>
        <div class="alan"><label>Toplam Satış Fiyatı</label>
          <input name="sale_price" type="number" step="0.01" value="${e(m.sale_price ?? 0)}"></div>
        <div class="alan"><label>Hisse Sayısı</label>
          <input name="share_count" type="number" min="1" max="28" value="${e(m.share_count ?? 7)}"></div>
        ${id ? `<div class="alan"><label>Durum</label>
          <select name="status">
            <option value="">— Değiştirme —</option>
            ${['Bekliyor', 'Kesimde', 'Kesildi', 'Hasta', 'Öldü'].map(s => `<option value="${s}"${m.status === s ? ' selected' : ''}>${s}</option>`).join('')}
          </select></div>` : ''}
      </div>
    </form>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="h-kaydet">Kaydet</button>`);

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
    if (f.age) govde.age = f.age.value.trim();
    govde.kesim_sirasi = f.kesim_sirasi && f.kesim_sirasi.value !== '' ? Number(f.kesim_sirasi.value) : null;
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
