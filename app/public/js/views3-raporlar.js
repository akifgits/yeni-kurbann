'use strict';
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
          <button data-sekme="eksikler" class="${sekme === 'eksikler' ? 'aktif' : ''}">Bilgisi Eksikler</button>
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
               <td>${Bicim.telefon(i.telefon)}</td>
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
              <th class="sag">Tutar</th><th>Yöntem</th><th>Makbuz</th>
             </tr></thead><tbody>
             ${items.map(i => `<tr>
               <td>${Bicim.tarihSaat(i.paid_at)}</td>
               <td>${e(i.musteri || '—')}</td>
               <td class="mono">${e(i.tag_no || '—')}${i.share_no ? ' / ' + i.share_no : ''}</td>
               <td class="sag"><strong>${Bicim.para2(i.amount)}</strong></td>
               <td>${e(i.method)}</td>
               <td class="sag"><button class="dugme kucuk" data-makbuz="${e(i.id)}">Makbuz</button></td>
             </tr>`).join('')}</tbody></table></div>`
          : '<div class="bos-durum">Ödeme yok.</div>';
        kutu.querySelectorAll('[data-makbuz]').forEach(b => {
          b.addEventListener('click', async () => {
            let makbuz;
            try {
              makbuz = await Api.get('/rapor/odeme-makbuz/' + b.dataset.makbuz);
            } catch (hata) {
              bildir(hata.message || 'Makbuz yüklenemedi.', 'hata');
              return;
            }
            const p = makbuz.payment || {};
            const gecmis = makbuz.gecmis || [];
            const satir = (ad, deger) =>
              `<tr><td><strong>${e(ad)}</strong></td><td>${e(deger == null ? '—' : deger)}</td></tr>`;
            const gecmisHtml = gecmis.length
              ? `<table class="tablo"><thead><tr>
                  <th>#</th><th class="sag">Tarih</th><th>Açıklama</th><th class="sag">Tutar</th>
                 </tr></thead><tbody>
                 ${gecmis.map((g, ix) => `<tr>
                   <td>${ix + 1}. ödeme</td>
                   <td class="sag">${e(Bicim.tarihSaat(g.paid_at))}</td>
                   <td>${e(g.description || '-')}</td>
                   <td class="sag">${Bicim.para2(g.amount)}</td>
                 </tr>`).join('')}
                 </tbody></table>`
              : '<div class="soluk">Kayıt yok</div>';
            const govde = `<table class="makbuz-tablo">
              ${satir('Müşteri', p.musteri)}
              ${satir('Adres', p.adres)}
              ${satir('Bu ödeme', Bicim.para2(p.amount))}
              ${satir('Hisse toplamı', Bicim.para2(p.price))}
              ${satir('Toplam ödenen', Bicim.para2(p.paid_amount))}
              ${satir('Kalan', Bicim.para2(p.kalan))}
              ${satir('Yöntem', p.method)}
              ${satir('Açıklama', p.description)}
              ${satir('Tahsil Eden', p.tahsil_eden)}
              ${satir('Tarih', Bicim.tarih(p.paid_at))}
              ${satir('Makbuz No', p.receipt_no)}
              ${satir('Tel1', Bicim.telefon(p.telefon))}
              ${satir('Tel2', Bicim.telefon(p.phone2))}
              ${satir('Referans', '—')}
              ${satir('Küpe No', p.tag_no)}
              ${satir('Büyük Baş', p.tur_ana)}
              ${satir('Kbaş Türü', p.tur_detay)}
              ${satir('Kesim Sıra', p.kesim_sirasi)}
              ${satir('Hisse No', p.share_no)}
              ${satir('Vekalet', p.vekalet ? 'Evet' : 'Hayır')}
             </table>
             <div class="makbuz-gecmis">
               <strong>Ödeme Geçmişi</strong>
               ${gecmisHtml}
             </div>`;
            Modal.ac('ÇATI Kurban Organizasyonu — Tahsilat Makbuzu',
              p.id ? govde : '<div class="bos-durum">Veri bulunamamıştır.</div>',
              `<button type="button" class="dugme" data-kapat>Kapat</button>`);
          });
        });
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

      if (sekme === 'eksikler') {
        const s = await Api.get('/rapor/bilgi-eksikler', { boy: 200 });
        const items = s.items || [];
        kutu.innerHTML = items.length
          ? `<div class="tablo-sarmal"><table class="tablo"><thead><tr>
              <th>Müşteri</th><th>Bölge</th><th>Telefon</th><th>Vekalet</th>
              <th>Adres</th><th>Eksik Bilgiler</th>
             </tr></thead><tbody>
             ${items.map(i => `<tr>
               <td><strong>${e(i.name || '—')}</strong></td>
               <td>${e(i.bolge || '—')}</td>
               <td class="${Number(i.telefon_yok) === 1 ? 'uyari-metin' : ''}">${Number(i.telefon_yok) === 1 ? '—' : e(Bicim.telefon(i.phone))}</td>
               <td class="${Number(i.vekalet_yok) === 1 ? 'uyari-metin' : ''}">${Number(i.vekalet) === 1 ? 'Var' : 'Yok'}</td>
               <td class="${Number(i.adres_yok) === 1 ? 'uyari-metin' : ''}">${Number(i.adres_yok) === 1 ? '—' : e(i.address)}</td>
               <td><span class="rozet kirmizi">${e(i.eksikler || '—')}</span></td>
             </tr>`).join('')}</tbody></table></div>`
          : '<div class="bos-durum">Veri bulunamamıştır.</div>';
      }
    } catch (hata) {
      kutu.innerHTML = `<div class="bos-durum uyari-metin">${e(hata.message)}</div>`;
    }
  }

  await ciz();
};
