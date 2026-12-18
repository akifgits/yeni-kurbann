/* ============================================================
   ÇATI Kurban — çekirdek: API istemcisi, oturum, yardımcılar
   Bağımlılık yok.
   ============================================================ */
'use strict';

// API kökü yapılandırılabilir: Capacitor gibi gömülü kabuklarda window.CK_API_KOK
// (örn. 'https://ornek.com/api') verilir; webde verilmezse '/api' (davranış aynı).
// Web kullanımında CK_API_KOK tanımlı değilse varsayılan '/api' kullanılır.
// Gömülü kabuk (webview) kullanacaksa güvenilir kök adresi, core.js
// yüklenmeden önce CK_API_KOK olarak sabitlenmelidir.
const API_KOK = (typeof window !== 'undefined' && window.CK_API_KOK) || '/api';

/* ---------------- Oturum ---------------- */

const Oturum = {
  anahtar: 'cati_token',

  token() {
    try { return localStorage.getItem(this.anahtar); } catch (e) { return null; }
  },

  ayarla(token) {
    try { localStorage.setItem(this.anahtar, token); } catch (e) {}
  },

  sil() {
    try { localStorage.removeItem(this.anahtar); } catch (e) {}
  },

  temizle() {
    this.sil();
    Kullanici.veri = null;
  }
};

/* ---------------- API ---------------- */

const Kullanici = { veri: null };

class ApiHata extends Error {
  constructor(mesaj, kod, alanlar) {
    super(mesaj);
    this.kod = kod;
    this.alanlar = alanlar || {};
  }
}

async function istek(yol, secenek = {}) {
  const basliklar = { 'Accept': 'application/json' };
  const token = Oturum.token();

  if (token) başlıkEkle(basliklar, 'Authorization', 'Bearer ' + token);

  let govde;
  if (secenek.govde !== undefined) {
    başlıkEkle(basliklar, 'Content-Type', 'application/json; charset=utf-8');
    govde = JSON.stringify(secenek.govde);
  }

  let yanit;
  try {
    yanit = await fetch(API_KOK + yol, {
      method: secenek.yontem || 'GET',
      headers: basliklar,
      body: govde,
      credentials: 'same-origin'
    });
  } catch (e) {
    throw new ApiHata('Sunucuya ulaşılamıyor. İnternet bağlantınızı kontrol edin.', 0);
  }

  const metin = await yanit.text();
  let veri = null;
  if (metin) {
    try { veri = JSON.parse(metin); } catch (e) { veri = null; }
  }

  // 401 → oturum bitti veya giriş reddedildi.
  // Sunucunun gerçek mesajını göster (yanlış şifre / kilit / süre dolması);
  // hepsini "oturum süresi doldu" diye göstermek tanılamayı engelliyordu.
  if (yanit.status === 401) {
    Oturum.temizle();
    if (!yol.startsWith('/giris')) {
      if (typeof Uygulama !== 'undefined') Uygulama.girisEkrani();
    }
    const mesaj = (veri && veri.error) || 'Oturum süresi doldu. Lütfen tekrar giriş yapın.';
    throw new ApiHata(mesaj, 401, (veri && veri.fields) || {});
  }

  if (!yanit.ok) {
    const mesaj = (veri && veri.error) || 'Beklenmeyen bir hata oluştu.';
    throw new ApiHata(mesaj, yanit.status, (veri && veri.fields) || {});
  }

  // Açılış sınaması (bot koruma) JSON yerine HTML'i 200 ile döndürebilir
  // (özellikle PWA ilk açılışı). Bir kez sayfayı yenile: sınama çerezi
  // oluşur, sonraki istek gerçek JSON alır. Üst üste yenilemeyi engelle.
  if (veri === null && metin && metin.trim().startsWith('<')) {
    let yenilenecek = false;
    try {
      const once = Number(sessionStorage.getItem('cati_challenge_yenile') || 0);
      if (Date.now() - once > 60000) {
        sessionStorage.setItem('cati_challenge_yenile', String(Date.now()));
        yenilenecek = true;
      }
    } catch (e) { yenilenecek = true; }
    if (yenilenecek) window.location.reload();
    throw new ApiHata('Sunucu doğrulanamadı. Sayfa yenileniyor; açılmazsa bağlantınızı kontrol edip tekrar deneyin.', 503);
  }

  // Boş gövde / "null" JSON da her yerde aynı güvenli hatayı üretmeli;
  // yoksa çağıran kod boş yanıtta İngilizce tip hatası gösterir.
  if (veri === null) {
    throw new ApiHata('Sunucu yanıtı okunamadı. Tekrar deneyin.', 0);
  }

  return veri;
}

function başlıkEkle(basliklar, ad, deger) {
  basliklar[ad] = deger;
}

const Api = {
  get: (yol, soru) => istek(yol + sorguMetni(soru)),
  post: (yol, govde) => istek(yol, { yontem: 'POST', govde }),
  put: (yol, govde) => istek(yol, { yontem: 'PUT', govde }),
  del: (yol) => istek(yol, { yontem: 'DELETE' }),
  token: () => Oturum.token()
};

function sorguMetni(nesne) {
  if (!nesne) return '';
  const p = new URLSearchParams();
  Object.keys(nesne).forEach(k => {
    const v = nesne[k];
    if (v !== undefined && v !== null && v !== '') p.append(k, v);
  });
  const s = p.toString();
  return s ? '?' + s : '';
}

/* ---------------- Biçimlendirme ---------------- */

const Bicim = {
  para(n) {
    const v = Number(n || 0);
    return '₺' + v.toLocaleString('tr-TR', { maximumFractionDigits: 0 });
  },

  para2(n) {
    const v = Number(n || 0);
    return '₺' + v.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  },

  tarih(iso) {
    if (!iso) return '—';
    const d = String(iso).slice(0, 10);
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(d);
    return m ? m[3] + '.' + m[2] + '.' + m[1] : '—';
  },

  tarihSaat(iso) {
    if (!iso) return '—';
    const s = String(iso).replace('T', ' ').slice(0, 16);
    const m = /^(\d{4})-(\d{2})-(\d{2})[ ](\d{2}):(\d{2})$/.exec(s);
    return m ? m[3] + '.' + m[2] + '.' + m[1] + ' ' + m[4] + ':' + m[5] : Bicim.tarih(iso);
  },

  bugun() {
    const d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  },

  telefon(t) {
    if (!t) return '—';
    let d = String(t).replace(/\D/g, '').replace(/^90/, '');
    if (d.length === 11 && d.startsWith('0')) d = d.slice(1);
    if (d.length === 10) {
      return '0' + d.slice(0, 3) + ' ' + d.slice(3, 6) + ' ' + d.slice(6, 8) + ' ' + d.slice(8);
    }
    return t;
  },

  waTel(t) {
    if (!t) return null;
    let d = String(t).replace(/\D/g, '');
    d = d.replace(/^0+/, '');
    if (d.length === 10) return '90' + d;
    if (d.startsWith('90') && d.length === 12) return d;
    return null;
  },

  tcMaske(son2) {
    if (!son2) return '—';
    return '••••••••' + son2;
  }
};

/* ---------------- Türkçe sıralama ---------------- */

const TR_ALFABE = 'abcçdefgğhıijklmnoöprsştuüvyz';

function trKucuk(s) {
  return String(s || '')
    .replace(/İ/g, 'i').replace(/I/g, 'ı')
    .replace(/Ş/g, 'ş').replace(/Ğ/g, 'ğ')
    .replace(/Ü/g, 'ü').replace(/Ö/g, 'ö').replace(/Ç/g, 'ç')
    .toLowerCase();
}

function trAnahtar(s) {
  const t = trKucuk(s);
  let out = '';
  for (const h of t) {
    const i = TR_ALFABE.indexOf(h);
    out += i >= 0 ? String(i).padStart(2, '0') : (h === ' ' ? '00' : '0' + h);
  }
  return out;
}

function trSirala(liste, alan) {
  return [...liste].sort((a, b) => {
    const x = alan ? (typeof alan === 'function' ? alan(a) : a[alan]) : a;
    const y = alan ? (typeof alan === 'function' ? alan(b) : b[alan]) : b;
    const kx = trAnahtar(x), ky = trAnahtar(y);
    return kx < ky ? -1 : kx > ky ? 1 : 0;
  });
}

/* ---------------- HTML yardımcıları ---------------- */

function e(deger) {
  return String(deger === null || deger === undefined ? '' : deger)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

function el(kod) {
  const t = document.createElement('template');
  t.innerHTML = kod.trim();
  return t.content.firstElementChild;
}

/* ---------------- Bildirim ---------------- */

function bildir(mesaj, tur) {
  const alan = document.getElementById('bildirim-alan');
  if (!alan) return;
  const d = document.createElement('div');
  d.className = 'bildirim' + (tur ? ' ' + tur : '');
  d.textContent = mesaj;
  alan.appendChild(d);
  setTimeout(() => {
    d.style.opacity = '0';
    d.style.transition = 'opacity .2s';
    setTimeout(() => d.remove(), 220);
  }, tur === 'hata' ? 6000 : 3200);
}

/* ---------------- Modal ---------------- */

const Modal = {
  ac(baslik, icerikHtml, altHtml, genis) {
    this.kapat();
    const arka = el(`
      <div class="modal-arka" role="dialog" aria-modal="true" aria-label="${e(baslik)}">
        <div class="modal${genis ? ' genis' : ''}">
          <div class="modal-baslik">
            <h2>${e(baslik)}</h2>
            <button type="button" class="dugme ikon" data-kapat aria-label="Kapat">✕</button>
          </div>
          <div class="modal-govde">${icerikHtml}</div>
          ${altHtml ? `<div class="modal-alt">${altHtml}</div>` : ''}
        </div>
      </div>`);

    document.body.appendChild(arka);
    document.body.style.overflow = 'hidden';

    arka.addEventListener('click', ev => {
      if (ev.target === arka || ev.target.closest('[data-kapat]')) this.kapat();
    });

    document.addEventListener('keydown', this._esc);

    const ilk = arka.querySelector('input, select, textarea, button');
    if (ilk) setTimeout(() => ilk.focus(), 30);

    return arka;
  },

  _esc(ev) {
    if (ev.key === 'Escape') Modal.kapat();
  },

  kapat() {
    const v = document.querySelector('.modal-arka');
    if (v) v.remove();
    document.body.style.overflow = '';
    document.removeEventListener('keydown', Modal._esc);
  },

  /** Onay penceresi */
  onay(baslik, mesaj, onayMetni = 'Onayla', tehlike = false) {
    return new Promise(cozum => {
      const arka = this.ac(
        baslik,
        `<p style="margin:0">${e(mesaj)}</p>`,
        `<button type="button" class="dugme" data-kapat>Vazgeç</button>
         <button type="button" class="dugme ${tehlike ? 'tehlike' : 'birincil'}" data-onay>${e(onayMetni)}</button>`
      );
      arka.querySelector('[data-onay]').addEventListener('click', () => {
        this.kapat();
        cozum(true);
      });
      arka.addEventListener('click', ev => {
        if (ev.target.closest('[data-kapat]')) cozum(false);
      });
    });
  }
};

// Service worker kaydı (her iki sayfa da): kurulumda istenen yükleme
// ölçütü; açılış sınaması çerezi oturduktan sonra (load) kaydolur.
if (typeof window !== 'undefined' && 'serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('./sw.js').catch(() => {});
  });
}
