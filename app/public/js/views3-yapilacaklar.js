'use strict';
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
