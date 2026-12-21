'use strict';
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
