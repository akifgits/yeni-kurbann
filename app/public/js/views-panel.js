'use strict';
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

