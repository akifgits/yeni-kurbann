/* ============================================================
   ÇATI Kurban — uygulama kabuğu: giriş, menü, yönlendirme
   ============================================================ */
'use strict';

/* Kamera taraması: tara.js yüklenemediyse düğme sessiz ölmesin. */
function kameraTaramaAc() {
  if (typeof KameraTara !== 'undefined' && KameraTara && typeof KameraTara.ac === 'function') {
    KameraTara.ac();
    return;
  }
  if (typeof bildir === 'function') {
    bildir('Tarama yüklenemedi. Sayfayı yenileyip tekrar deneyin.', 'hata');
  }
}

const Uygulama = {
  donemler: [],
  aktifDonem: null,
  menu: [],
  aktifSayfa: 'panel',

  async baslat() {
    if (Oturum.token()) {
      try {
        await this.oturumYukle();
        await this.donemYukle();
        await this.menuYukle();
        this.kabukCiz();
        this.sayfaAc(this.aktifSayfa);
        this.bekleyenEtiketKontrol();
        return;
      } catch (hata) {
        Oturum.temizle();
      }
    }
    this.girisEkrani();
  },

  /* ---------------- Giriş ---------------- */

  girisEkrani() {
    const kok = document.getElementById('kok');
    kok.innerHTML = `
      <div class="giris-sayfa">
        <form class="giris-kart" id="giris-form" novalidate>
          <div class="giris-logo">Ç</div>
          <h1>ÇATI Kurban<br>Organizasyon Sistemi</h1>
          <p class="alt">Yönetim paneline giriş</p>

          <div class="alan" style="margin-bottom:14px">
            <label for="g-email">E-posta</label>
            <input id="g-email" name="email" type="email" autocomplete="username" required>
          </div>
          <div class="alan" style="margin-bottom:18px">
            <label for="g-sifre">Şifre</label>
            <input id="g-sifre" name="password" type="password" autocomplete="current-password" required>
          </div>

          <button type="submit" class="dugme birincil" style="width:100%" id="g-gir">Giriş Yap</button>
          <button type="button" class="dugme" style="width:100%;margin-top:10px" id="g-tara">Kamerayla Etiket Tara</button>

          <p class="alt" style="margin-top:18px;text-align:center;font-size:12px">
            Hesabınız yoksa yöneticinizden davet almanız gerekir.
          </p>
        </form>
      </div>`;

    const form = document.getElementById('giris-form');
    form.addEventListener('submit', async ev => {
      ev.preventDefault();
      const dugme = document.getElementById('g-gir');
      dugme.disabled = true;
      dugme.textContent = 'Giriş yapılıyor…';

      try {
        const sonuc = await Api.post('/giris', {
          email: form.email.value.trim(),
          password: form.password.value
        });
        Oturum.ayarla(sonuc.token);
        Kullanici.veri = sonuc.user;

        // İlk giriş: şifre değiştirme zorunlu
        if (sonuc.user && sonuc.user.must_change_password) {
          this.sifreDegistirEkrani();
          return;
        }

        await this.donemYukle();
        await this.menuYukle();
        this.kabukCiz();
        this.sayfaAc('panel');
        this.bekleyenEtiketKontrol();
        bildir('Hoş geldiniz.', null);
      } catch (hata) {
        bildir(hata.message, 'hata');
        dugme.disabled = false;
        dugme.textContent = 'Giriş Yap';
      }
    });

    const taraDugme = document.getElementById('g-tara');
    if (taraDugme) taraDugme.addEventListener('click', kameraTaramaAc);

    setTimeout(() => form.email.focus(), 50);
  },

  sifreDegistirEkrani() {
    const kok = document.getElementById('kok');
    kok.innerHTML = `
      <div class="giris-sayfa">
        <form class="giris-kart" id="sifre-form" novalidate>
          <div class="giris-logo">🔑</div>
          <h1>Şifrenizi Belirleyin</h1>
          <p class="alt">İlk girişte geçici şifrenizi değiştirmeniz gerekir.</p>

          <div class="alan" style="margin-bottom:14px">
            <label>Mevcut (geçici) şifre</label>
            <input name="mevcut" type="password" autocomplete="current-password" required>
          </div>
          <div class="alan" style="margin-bottom:14px">
            <label>Yeni şifre</label>
            <input name="yeni" type="password" autocomplete="new-password" minlength="8" required>
            <span class="ipucu">En az 8 karakter.</span>
          </div>
          <div class="alan" style="margin-bottom:18px">
            <label>Yeni şifre (tekrar)</label>
            <input name="tekrar" type="password" autocomplete="new-password" minlength="8" required>
          </div>

          <button type="submit" class="dugme birincil" style="width:100%">Kaydet ve Devam Et</button>
        </form>
      </div>`;

    document.getElementById('sifre-form').addEventListener('submit', async ev => {
      ev.preventDefault();
      const f = ev.target;
      if (f.yeni.value !== f.tekrar.value) {
        bildir('Şifreler eşleşmiyor.', 'hata');
        return;
      }
      try {
        await Api.post('/sifre-degistir', {
          mevcut: f.mevcut.value,
          yeni: f.yeni.value
        });
        bildir('Şifreniz güncellendi. Lütfen tekrar giriş yapın.', null);
        Oturum.temizle();
        this.girisEkrani();
      } catch (hata) {
        bildir(hata.message, 'hata');
      }
    });
  },

  /* Kamerayla taranıp girişte bekleyen etiket var mı? */
  bekleyenEtiketKontrol() {
    let id = null;
    try {
      id = sessionStorage.getItem('bekleyen_etiket_id');
      if (id) sessionStorage.removeItem('bekleyen_etiket_id');
    } catch (e) { /* saklama yoksa bekleyen yok demektir */ }
    if (id && typeof etiketGoster === 'function') etiketGoster(id);
  },

  /* ---------------- Veri yükleme ---------------- */

  async oturumYukle() {
    const r = await Api.get('/ben');
    Kullanici.veri = r.user;
  },

  async donemYukle() {
    try {
      const [liste, aktif] = await Promise.all([
        Api.get('/donemler').catch(() => ({ items: [] })),
        Api.get('/donem/aktif').catch(() => ({ period: null }))
      ]);
      this.donemler = liste.items || [];
      this.aktifDonem = aktif.period || null;
    } catch (e2) { /* sorun değil */ }
  },

  async menuYukle() {
    try {
      const r = await Api.get('/menu-tanimlari');
      this.menu = r.etkin || [];
    } catch (e2) {
      this.menu = ['dashboard', 'customers', 'animals', 'shares', 'reports'];
    }
  },

  /* ---------------- Kabuk ---------------- */

  kabukCiz() {
    const kok = document.getElementById('kok');
    const u = Kullanici.veri || {};

    const MENU_AD = {
      dashboard: 'Genel Bakış', customers: 'Müşteriler', animals: 'Hayvanlar',
      shares: 'Hisseler', payments: 'Ödeme Takibi', slaughter: 'Kesim Planlama',
      distribution: 'Et Dağıtımı', accounting: 'Muhasebe', regions: 'Bölgeler',
      reports: 'Raporlar', users: 'Kullanıcılar'
    };

    const SAYFA_ESLEME = {
      dashboard: 'panel', customers: 'musteriler', animals: 'hayvanlar',
      shares: 'hisseler', payments: 'odemeler', slaughter: 'kesim',
      distribution: 'dagitim', accounting: 'muhasebe', regions: 'bolgeler',
      reports: 'raporlar', users: 'kullanicilar'
    };

    const aktifKod = Object.keys(SAYFA_ESLEME).find(k => SAYFA_ESLEME[k] === this.aktifSayfa);

    kok.innerHTML = `
      <div class="uygulama">
        <aside class="kenar">
          <div class="kenar-marka">
            <strong>ÇATI Kurban</strong>
            <span>Yönetim</span>
          </div>
          <nav>
            ${this.menu.map(kod => `
              <a href="#${SAYFA_ESLEME[kod] || kod}" data-sayfa="${SAYFA_ESLEME[kod] || kod}"
                 class="${kod === aktifKod ? 'aktif' : ''}">${e(MENU_AD[kod] || kod)}</a>
            `).join('')}
            <a href="#" id="tara-link">Kamera ile Tara</a>
            ${u.role === 'admin' ? `
              <a href="#yapilacaklar" data-sayfa="yapilacaklar" class="${this.aktifSayfa === 'yapilacaklar' ? 'aktif' : ''}"
                 style="margin-top:10px;border-top:1px solid rgba(255,255,255,.08);padding-top:12px">
                Sırada Sende
              </a>
              <a href="#donem" data-sayfa="donem" class="${this.aktifSayfa === 'donem' ? 'aktif' : ''}">
                Dönem Yönetimi
              </a>
              <a href="#yedek" data-sayfa="yedek" class="${this.aktifSayfa === 'yedek' ? 'aktif' : ''}">
                Yedek
              </a>` : ''}
          </nav>
          <div class="kenar-alt">
            ${e(u.full_name || u.email || '')}<br>
            <span style="text-transform:uppercase;font-size:10px;letter-spacing:.1em">${e(u.role || '')}</span>
            <div style="margin-top:10px">
              <a href="#" id="cikis" style="color:#7fa89b;font-size:12px">Çıkış yap</a>
            </div>
          </div>
        </aside>

        <div class="icerik">
          <header class="ust">
            <div class="ust-baslik" id="ust-baslik">Yönetim Paneli</div>
            <div class="ust-bilgi">${e(u.email || '')}</div>
            ${this.aktifDonem
              ? `<span class="rozet-donem">${e(this.aktifDonem.name)}</span>`
              : `<span class="rozet-donem gecmis">Dönem yok</span>`}
            ${this.donemler.length > 1
              ? `<select class="donem-secici" id="donem-sec" title="Dönem seç">
                   ${this.donemler.map(d => `<option value="${d.id}"${this.aktifDonem && d.id === this.aktifDonem.id ? ' selected' : ''}>
                     ${d.year}${Number(d.is_active) === 1 ? ' (aktif)' : ' (geçmiş)'}
                   </option>`).join('')}
                 </select>`
              : ''}
            <button class="dugme kucuk" id="sifre-degistir">Şifremi Değiştir</button>
          </header>
          <main id="sayfa"></main>
        </div>
      </div>`;

    // Menü tıklamaları
    kok.querySelectorAll('[data-sayfa]').forEach(a => {
      a.addEventListener('click', ev => {
        ev.preventDefault();
        this.sayfaAc(a.dataset.sayfa);
      });
    });

    const cikis = kok.querySelector('#cikis');
    if (cikis) {
      cikis.addEventListener('click', async ev => {
        ev.preventDefault();
        try { await Api.post('/cikis'); } catch (e2) {}
        Oturum.temizle();
        this.girisEkrani();
      });
    }

    const tl = kok.querySelector('#tara-link');
    if (tl) tl.addEventListener('click', ev => { ev.preventDefault(); kameraTaramaAc(); });

    const sd = kok.querySelector('#sifre-degistir');
    if (sd) sd.addEventListener('click', () => this.sifreModal());

    const ds = kok.querySelector('#donem-sec');
    if (ds) {
      ds.addEventListener('change', async ev => {
        const secili = this.donemler.find(d => d.id === ev.target.value);
        if (!secili) return;
        if (Number(secili.is_active) !== 1) {
          bildir('Geçmiş dönem salt okunur. Yalnız görüntüleme yapılabilir.', 'uyari');
        }
        this.aktifDonem = secili;
        this.kabukCiz();
        this.sayfaAc(this.aktifSayfa);
      });
    }
  },

  sifreModal() {
    const arka = Modal.ac('Şifremi Değiştir', `
      <form id="sd-form">
        <div class="form-izgara">
          <div class="alan tam"><label>Mevcut şifre</label>
            <input name="mevcut" type="password" autocomplete="current-password" required></div>
          <div class="alan tam"><label>Yeni şifre</label>
            <input name="yeni" type="password" autocomplete="new-password" minlength="8" required>
            <span class="ipucu">En az 8 karakter.</span></div>
          <div class="alan tam"><label>Yeni şifre (tekrar)</label>
            <input name="tekrar" type="password" autocomplete="new-password" minlength="8" required></div>
        </div>
      </form>`,
      `<button type="button" class="dugme" data-kapat>Vazgeç</button>
       <button type="button" class="dugme birincil" id="sd-kaydet">Kaydet</button>`);

    arka.querySelector('#sd-kaydet').addEventListener('click', async () => {
      const f = arka.querySelector('#sd-form');
      if (f.yeni.value !== f.tekrar.value) {
        bildir('Şifreler eşleşmiyor.', 'hata');
        return;
      }
      try {
        await Api.post('/sifre-degistir', { mevcut: f.mevcut.value, yeni: f.yeni.value });
        Modal.kapat();
        bildir('Şifre değişti. Lütfen tekrar giriş yapın.', null);
        Oturum.temizle();
        this.girisEkrani();
      } catch (hata) {
        bildir(hata.message, 'hata');
      }
    });
  },

  /* ---------------- Sayfa açma ---------------- */

  sayfaAc(kod) {
    // Geçmiş dönem kontrolü
    if (this.aktifDonem && Number(this.aktifDonem.is_active) !== 1) {
      bildir('Geçmiş dönem görüntüleniyor — düzenleme kapalı.', 'uyari');
    }

    this.aktifSayfa = kod;
    const hedef = document.getElementById('sayfa');
    if (!hedef) return;

    // Menü vurgusu
    document.querySelectorAll('.kenar a[data-sayfa]').forEach(a => {
      a.classList.toggle('aktif', a.dataset.sayfa === kod);
    });

    const g = Gorunum[kod];
    if (typeof g === 'function') {
      Promise.resolve(g(hedef)).catch(hata => {
        hedef.innerHTML = `<div class="sayfa"><div class="kart">
          <div class="bos-durum uyari-metin">${e(hata.message)}</div></div></div>`;
      });
    } else {
      hedef.innerHTML = `<div class="sayfa"><div class="kart">
        <div class="bos-durum">Bu bölüm henüz hazır değil.</div></div></div>`;
    }

    if (location.hash !== '#' + kod) {
      history.replaceState(null, '', '#' + kod);
    }
  }
};

/* ---------------- Başlat ---------------- */

window.addEventListener('DOMContentLoaded', () => {
  Uygulama.baslat().catch(hata => {
    document.getElementById('kok').innerHTML =
      `<div class="giris-sayfa"><div class="giris-kart">
        <h1>Başlatılamadı</h1>
        <p class="alt">${e(hata.message)}</p>
        <button class="dugme birincil" onclick="location.reload()">Tekrar Dene</button>
      </div></div>`;
  });
});
