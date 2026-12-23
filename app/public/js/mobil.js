/* ============================================================
   ÇATI Kurban — Kurban Takip Mobil (PWA ilk sürüm)
   Bağımlılık: core.js (Api, Oturum, Bicim, Modal, bildir).
   Masaüstü kabuğu (app.js) KULLANILMAZ; giriş deseni app.js'den
   aynen alınmıştır. QR okutma: bağlantı ile (mobil.html?etiket=ID)
   ya da kamerayla (tara.js + qr-oku.js).
   ============================================================ */
'use strict';

/* ---------------- Sabitler (views.js / Slaughter ile aynı sıra) ---------------- */

const MOBIL_ASAMALAR = [
  ['Kesimhane', 'Kesimhane'],
  ['Parcalama', 'Parçalama'],
  ['Paketleme', 'Paketleme'],
  ['KesimhanedenTeslim', 'Kesimhaneden Teslim'],
  ['DagitimBolgesineVerildi', 'Dağıtım Bölgesine Verildi'],
  ['SurucuAldi', 'Sürücü Aldı'],
  ['TeslimEdildi', 'Teslim Edildi']
];
const MOBIL_ODEME_YONTEMLERI = [
  ['Nakit', 'Nakit'], ['Havale', 'Havale'], ['EFT', 'EFT'],
  ['KrediKarti', 'Kredi Kartı'], ['Diger', 'Diğer']
];
const MOBIL_TESLIM_YONTEMLERI = [
  ['Elden', 'Elden Teslim'], ['Kargo', 'Kargo ile Teslim'],
  ['Surucu', 'Sürücü ile Teslim'], ['Diger', 'Diğer Teslim']
];
const MOBIL_TUR_AD = { odeme: 'Ödeme', asama: 'Aşama', teslim: 'Teslim' };
const MOBIL_QR_YEDEK_MESAJ = 'Bu telefonda kamera taraması açılamıyor. Telefonun kamera uygulamasıyla etiketteki QR\'ı okut - bağlantı bu uygulamayı açar.';

const MobilDurum = {
  userId: null,
  bolgeler: [],
  bolgeSecili: '',
  asamaSecili: '',
  arama: '',
  geriSayfa: 'ana',
  gonderiliyor: false,
  senkronPromise: null,
  swHaberVerildi: false
};

/* ---------------- Depolama yedeği (localStorage yoksa bellek) ---------------- */

const bellekDepo = {
  _m: new Map(),
  getItem(k) { return this._m.has(k) ? this._m.get(k) : null; },
  setItem(k, v) { this._m.set(k, String(v)); },
  removeItem(k) { this._m.delete(k); }
};

function varsayilanDepolama() {
  try {
    if (typeof localStorage !== 'undefined') {
      localStorage.setItem('__cati_test', '1');
      localStorage.removeItem('__cati_test');
      return localStorage;
    }
  } catch (e2) { /* gizli mod vb. */ }
  return bellekDepo;
}

/* ---------------- Kimlik (clientRequestId) ---------------- */

function mobilUuidUret() {
  try {
    const kr = typeof crypto !== 'undefined' ? crypto : null;
    if (kr && typeof kr.randomUUID === 'function') return kr.randomUUID();
  } catch (e2) { /* yedeğe düş */ }
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
    const r = (Math.random() * 16) | 0;
    const v = c === 'x' ? r : ((r & 0x3) | 0x8);
    return v.toString(16);
  });
}

/* ============================================================
   Çevrimdışı kuyruk
   Anahtar: 'cati_kuyruk:v1:' + userId
   Kayıt: clientRequestId, tur, shareId, govde, olusturmaZamani,
          denemeSayisi, durum, hataMetni, etiket (+ ozet, gösterim için)
   Bu bölüm DOM'a bağımlı değildir; node testi izole çalıştırır.
   ============================================================ */

function kuyrukAnahtari(userId) {
  return 'cati_kuyruk:v1:' + userId;
}

function mParaMetni(n) {
  const v = Number(n || 0);
  try {
    return '₺' + v.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  } catch (e2) {
    return '₺' + v.toFixed(2);
  }
}

function kuyrukOzet(tur, govde) {
  const g = govde || {};
  if (tur === 'odeme') {
    return (mParaMetni(g.amount) + ' · ' + (g.method || 'Nakit')).trim();
  }
  if (tur === 'asama') {
    const a = MOBIL_ASAMALAR.find(x => x[0] === g.asama);
    return a ? a[1] : String(g.asama || '');
  }
  if (tur === 'teslim') {
    return [g.recipient || '', g.method || ''].filter(Boolean).join(' · ');
  }
  return '';
}

const Kuyruk = {
  anahtar: kuyrukAnahtari,

  oku(userId, depolama) {
    if (!userId) return [];
    const d = depolama || varsayilanDepolama();
    try {
      const ham = d.getItem(kuyrukAnahtari(userId));
      if (!ham) return [];
      const parsed = JSON.parse(ham);
      return Array.isArray(parsed) ? parsed : [];
    } catch (e2) {
      return [];
    }
  },

  yaz(userId, liste, depolama) {
    if (!userId) return false;
    const d = depolama || varsayilanDepolama();
    try {
      d.setItem(kuyrukAnahtari(userId), JSON.stringify(liste || []));
      return true;
    } catch (e2) {
      return false;
    }
  },

  ekle(userId, taslak, depolama) {
    const liste = this.oku(userId, depolama);
    const kayit = {
      clientRequestId: (taslak && taslak.clientRequestId) || mobilUuidUret(),
      tur: taslak.tur,
      shareId: taslak.shareId,
      govde: taslak.govde || {},
      olusturmaZamani: taslak.olusturmaZamani || new Date().toISOString(),
      denemeSayisi: Number(taslak.denemeSayisi || 0),
      durum: taslak.durum || 'bekliyor',
      hataMetni: taslak.hataMetni !== undefined ? taslak.hataMetni : null,
      etiket: taslak.etiket || '',
      ozet: taslak.ozet || kuyrukOzet(taslak.tur, taslak.govde || {})
    };
    liste.push(kayit);
    this.yaz(userId, liste, depolama);
    return kayit;
  },

  sil(userId, clientRequestId, depolama) {
    const liste = this.oku(userId, depolama)
      .filter(k => k.clientRequestId !== clientRequestId);
    this.yaz(userId, liste, depolama);
    return liste;
  },

  tumunuSil(userId, depolama) {
    this.yaz(userId, [], depolama);
  },

  guncelle(userId, clientRequestId, yama, depolama) {
    const liste = this.oku(userId, depolama);
    const kayit = liste.find(k => k.clientRequestId === clientRequestId);
    if (!kayit) return null;
    Object.assign(kayit, yama || {});
    this.yaz(userId, liste, depolama);
    return kayit;
  },

  /** Gönderilmeyi bekleyenler: bekliyor + hata (atlandı sayılmaz) */
  say(userId, depolama) {
    return this.oku(userId, depolama).filter(k => k.durum !== 'atlandi').length;
  }
};

/**
 * Kuyruğu sırayla gönderir; İLK hatada durur.
 * gonder(kayit): Promise döndürür; hata nesnesinde .kod + .message beklenir.
 * 401 → kayıt bekliyor kalır, kuyruk silinmez, {durum:'oturum'}.
 * Kod 0 / 5xx → kayıt bekliyor kalır, {durum:'ag'} (sessiz bekle).
 * Diğer 4xx → kayıt 'hata' olur, hataMetni saklanır, {durum:'hata'}.
 * 'atlandi' kayıtlar gönderilmeden geçilir; 'hata' kaydı otomatik
 * yeniden denenmez (Tekrar Dene / Sil kullanıcı işidir).
 */
async function kuyrukSenkronEt(secenek) {
  const userId = secenek.userId;
  const depolama = secenek.depolama;
  const gonder = secenek.gonder;
  let liste = Kuyruk.oku(userId, depolama);
  let gonderilen = 0;

  for (const kayit of [...liste]) {
    if (kayit.durum === 'atlandi') continue;
    if (kayit.durum === 'hata') return { durum: 'hata', gonderilen, kayit };
    if (kayit.durum !== 'bekliyor') continue;

    kayit.denemeSayisi = (Number(kayit.denemeSayisi || 0)) + 1;
    Kuyruk.yaz(userId, liste, depolama);

    try {
      await gonder({
        ...kayit,
        govde: { ...(kayit.govde || {}) }
      });
    } catch (hata) {
      const kod = hata && typeof hata.kod === 'number' ? hata.kod : 0;
      const mesaj = (hata && hata.message) || 'Gönderim başarısız.';
      const guncel = liste.find(k => k.clientRequestId === kayit.clientRequestId);
      if (guncel) guncel.hataMetni = mesaj;
      if (kod === 401) {
        Kuyruk.yaz(userId, liste, depolama);
        return { durum: 'oturum', gonderilen, kayit: guncel || kayit };
      }
      if (kod === 0 || kod >= 500) {
        Kuyruk.yaz(userId, liste, depolama);
        return { durum: 'ag', gonderilen, kayit: guncel || kayit };
      }
      if (guncel) guncel.durum = 'hata';
      Kuyruk.yaz(userId, liste, depolama);
      return { durum: 'hata', gonderilen, kayit: guncel || kayit };
    }

    liste = liste.filter(k => k.clientRequestId !== kayit.clientRequestId);
    Kuyruk.yaz(userId, liste, depolama);
    gonderilen++;
  }
  return { durum: 'tamam', gonderilen };
}

/* ---------------- Doğrudan gönderim / kuyruğa alma ---------------- */

function mobilUcu(tur, shareId) {
  const k = '/dagitim/' + encodeURIComponent(shareId);
  if (tur === 'odeme') return k + '/odeme';
  if (tur === 'asama') return k + '/asama';
  return k + '/teslim';
}

/**
 * Önce ağdan göndermeyi dener. Ağ hatası (kod 0) ise kuyruğa alır.
 * Sunucu hatası (4xx dahil 401) kuyruğa ALINMAZ, hata yukarı fırlatılır.
 * clientRequestId: V::dogrula() bilinmeyen alanı reddetmez (gövdeyi
 * aynen döndürür); bu yüzden yalnız odeme gövdesine ileri uyumluluk
 * alanı olarak eklenir. Sunucu şeması bu turda değişmez, alan şimdilik
 * yok sayılır; kuyruk kaydı aynı kimliği her denemede aynen taşır.
 */
async function kaydetVeyaKuyruga(tur, shareId, govde, etiket) {
  const clientRequestId = mobilUuidUret();
  const gonderilecek = { ...(govde || {}) };
  if (tur === 'odeme') gonderilecek.clientRequestId = clientRequestId;

  try {
    const sonuc = await Api.post(mobilUcu(tur, shareId), gonderilecek);
    return { tur: 'gonderildi', sonuc, clientRequestId };
  } catch (hata) {
    if (hata && hata.kod === 0) {
      if (MobilDurum.userId) {
        Kuyruk.ekle(MobilDurum.userId, {
          tur, shareId, govde: gonderilecek, clientRequestId, etiket
        });
      }
      bildir('Kaydedildi. Gönderilmek üzere bekliyor.');
      return { tur: 'kuyruk', clientRequestId };
    }
    throw hata;
  }
}

async function kayitGonder(kayit) {
  const govde = { ...(kayit.govde || {}) };
  if (kayit.tur === 'odeme' && !govde.clientRequestId) {
    govde.clientRequestId = kayit.clientRequestId;
  }
  return Api.post(mobilUcu(kayit.tur, kayit.shareId), govde);
}

/* ---------------- Yerel yardımcılar (views.js desenlerinin mobil kopyası) ---------------- */

function mDebounce(fn, ms) {
  let t;
  return function (...args) {
    clearTimeout(t);
    t = setTimeout(() => fn.apply(this, args), ms);
  };
}

function mAsamaEtiket(kod) {
  const a = MOBIL_ASAMALAR.find(x => x[0] === kod);
  return a ? a[1] : (kod || '—');
}

function mOdemeRozet(durum) {
  const m = { Bekliyor: 'kirmizi', Kismi: 'turuncu', Odendi: 'yesil' };
  const t = { Bekliyor: 'Bekliyor', Kismi: 'Kısmi', Odendi: 'Ödendi' };
  return `<span class="rozet buyuk ${m[durum] || 'gri'}">${t[durum] || e(durum)}</span>`;
}

function mOdemeDurumuHesapla(price, paid) {
  const p = Number(paid || 0);
  if (p <= 0) return 'Bekliyor';
  return p >= Number(price || 0) ? 'Odendi' : 'Kismi';
}

function mKesimSirasiSayi(v) {
  if (v === null || v === undefined || v === '') return null;
  const n = Number(v);
  return Number.isFinite(n) ? n : null;
}

function mKesimSirasiMetni(v) {
  const n = mKesimSirasiSayi(v);
  if (n === null) return '—';
  return n.toLocaleString('tr-TR', { maximumFractionDigits: 2 });
}

/* Kesim sırası artan; sırası olmayanlar sonda, sonra etiket (küpe) + hisse no */
function mKesimSirasiSirala(liste) {
  return [...(liste || [])].sort((a, b) => {
    const x = mKesimSirasiSayi(a && a.kesim_sirasi);
    const y = mKesimSirasiSayi(b && b.kesim_sirasi);
    if (x === null && y !== null) return 1;
    if (x !== null && y === null) return -1;
    if (x !== null && y !== null && x !== y) return x - y;
    const etiketFark = String((a && a.tag_no) || '').localeCompare(String((b && b.tag_no) || ''), 'tr');
    if (etiketFark) return etiketFark;
    return Number((a && a.share_no) || 0) - Number((b && b.share_no) || 0);
  });
}

function mHisseYazisi(h) {
  const no = (h && h.share_no !== undefined && h.share_no !== null && h.share_no !== '') ? h.share_no : '—';
  return (h && h.share_count) ? `${no}/${h.share_count}` : `${no}`;
}

function mTeslimRozet(h) {
  const teslimEdildi = !!h && (h.stage === 'TeslimEdildi' || h.asama === 'TeslimEdildi' || !!h.teslim || !!h.teslim_alan || !!h.delivered_at);
  return teslimEdildi
    ? '<span class="rozet buyuk yesil">Teslim edildi</span>'
    : '<span class="rozet buyuk gri">Bekliyor</span>';
}

function mTelHref(telefon) {
  if (!telefon) return '';
  const wa = Bicim.waTel(telefon);
  return wa ? 'tel:+' + wa : 'tel:+' + String(telefon).replace(/\D/g, '');
}

function mEtiketMetni(h) {
  const musteri = (h && (h.alici || h.musteri)) || '';
  const temel = `${(h && h.tag_no) || ''} / ${(h && h.share_no) || ''}. hisse`;
  return musteri ? temel + ' — ' + musteri : temel;
}

function mTutarParse(metin) {
  let s = String(metin || '').trim().replace(/\s/g, '').replace(/₺/g, '');
  if (s.includes('.') && s.includes(',')) s = s.replace(/\./g, '').replace(',', '.');
  else if (s.includes(',')) s = s.replace(',', '.');
  const n = Number(s);
  return Number.isFinite(n) ? n : NaN;
}

function mYuvarla(n) {
  return Math.round(Number(n || 0) * 100) / 100;
}

function mAlanHatalariGoster(kok, alanlar) {
  if (!kok || !alanlar) return;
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

function mKullaniciIdSakla(user) {
  if (!user || !user.id) return;
  MobilDurum.userId = user.id;
  const d = varsayilanDepolama();
  try {
    d.setItem('cati_mobil:userId', user.id);
    // Çevrimdışı açılışta /ben yenilenemezse kabuk için yalnız genel profil
    d.setItem('cati_mobil:kullanici', JSON.stringify({
      id: user.id, email: user.email || '', full_name: user.full_name || '',
      role: user.role || '', region_id: user.region_id || null
    }));
  } catch (e2) { /* sorun değil */ }
}

function mSonUserId() {
  try {
    return varsayilanDepolama().getItem('cati_mobil:userId');
  } catch (e2) {
    return null;
  }
}

function mSakliKullanici() {
  try {
    const ham = varsayilanDepolama().getItem('cati_mobil:kullanici');
    return ham ? JSON.parse(ham) : null;
  } catch (e2) {
    return null;
  }
}

function mKuyrukSayisi() {
  const uid = MobilDurum.userId || mSonUserId();
  return uid ? Kuyruk.say(uid) : 0;
}

function mKok() {
  return document.getElementById('kok');
}

function mCiz(html) {
  const kok = mKok();
  if (kok) kok.innerHTML = html;
  if (typeof window !== 'undefined') window.scrollTo(0, 0);
}

function mBaslikHtml(baslik, geriMetni, logoHtml) {
  return `
    <header class="m-ust">
      ${geriMetni ? `<button type="button" class="dugme m-geri" id="m-geri-dugme">← ${e(geriMetni)}</button>` : ''}
      ${logoHtml || ''}
      <h1 class="m-ust-baslik">${e(baslik)}</h1>
    </header>`;
}

function mEtiketId() {
  try {
    return new URLSearchParams(location.search).get('etiket');
  } catch (e2) {
    return null;
  }
}

function mBaglantiHtml() {
  const online = typeof navigator === 'undefined' || navigator.onLine !== false;
  return `<span id="m-baglanti" class="rozet buyuk ${online ? 'yesil' : 'kirmizi'}">${online ? 'Çevrimiçi' : 'Çevrimdışı'}</span>`;
}

function mBaglantiGuncelle() {
  const el2 = document.getElementById('m-baglanti');
  const online = typeof navigator === 'undefined' || navigator.onLine !== false;
  if (el2) {
    el2.className = 'rozet buyuk ' + (online ? 'yesil' : 'kirmizi');
    el2.textContent = online ? 'Çevrimiçi' : 'Çevrimdışı';
  }
  const gonderBtn = document.getElementById('m-bekleyen-gonder');
  if (gonderBtn) {
    gonderBtn.disabled = !online || MobilDurum.gonderiliyor || mKuyrukSayisi() === 0;
  }
}

/* ---------------- Senkron (kuyruğu gönder) ---------------- */

function mSenkronKilidi(kilitli) {
  MobilDurum.gonderiliyor = kilitli;
  if (typeof document === 'undefined') return;
  document.querySelectorAll('.m-kilit').forEach(elm => {
    elm.disabled = kilitli;
  });
  const gonderBtn = document.getElementById('m-bekleyen-gonder');
  if (gonderBtn) {
    gonderBtn.textContent = kilitli ? 'Gönderiliyor…' : 'Şimdi Gönder';
    gonderBtn.disabled = kilitli
      || (typeof navigator !== 'undefined' && navigator.onLine === false)
      || mKuyrukSayisi() === 0;
  }
}

function senkronBaslat() {
  if (MobilDurum.senkronPromise) return MobilDurum.senkronPromise;
  if (!MobilDurum.userId || !Oturum.token()) return Promise.resolve(null);
  if (typeof navigator !== 'undefined' && navigator.onLine === false) return Promise.resolve(null);
  if (mKuyrukSayisi() === 0) return Promise.resolve({ durum: 'tamam', gonderilen: 0 });

  mSenkronKilidi(true);
  MobilDurum.senkronPromise = (async () => {
    let sonuc = null;
    try {
      sonuc = await kuyrukSenkronEt({
        userId: MobilDurum.userId,
        gonder: kayitGonder
      });
      if (sonuc && sonuc.durum === 'tamam' && sonuc.gonderilen > 0) {
        bildir(sonuc.gonderilen + ' işlem gönderildi.');
      } else if (sonuc && sonuc.durum === 'hata' && !document.getElementById('m-bekleyen-liste')) {
        bildir('Bir işlem gönderilemedi: ' + ((sonuc.kayit && sonuc.kayit.hataMetni) || ''), 'hata');
      }
      // 401'de core.js Uygulama.girisEkrani() çağırır; kuyruk silinmez.
    } catch (hata) {
      // kuyrukSenkronEt hataları yutar; burası beklenmeyen durumlar içindir
      sonuc = { durum: 'hata', gonderilen: 0 };
    } finally {
      MobilDurum.senkronPromise = null;
      mSenkronKilidi(false);
    }
    return sonuc;
  })();
  return MobilDurum.senkronPromise;
}

function mCevrimiciDegisti() {
  mBaglantiGuncelle();
  if (typeof navigator === 'undefined' || navigator.onLine === false) return;
  if (!MobilDurum.userId || !Oturum.token()) return;
  const p = senkronBaslat();
  if (p) {
    p.then(() => {
      if (document.getElementById('m-bekleyen-liste') && Oturum.token()) {
        bekleyenIslemlerCiz();
      }
    }).catch(() => {});
  }
}

/* ============================================================
   Giriş ekranı (app.js deseni)
   ============================================================ */

function girisEkrani() {
  const kok = mKok();
  if (!kok) return;
  Modal.kapat();
  const bekleyen = mKuyrukSayisi();

  kok.innerHTML = `
    <div class="giris-sayfa">
      <form class="giris-kart" id="m-giris-form" novalidate>
        <img class="giris-logo-img" src="icons/icon-512.png" alt="ÇATI Kurban" width="72" height="72">
        <h1>Kurban Takip Mobil</h1>
        <p class="alt">Saha giriş ekranı</p>
        ${bekleyen > 0 ? `<div class="uyari-cubuk" role="status">Gönderilmemiş ${bekleyen} işlem bekliyor.</div>` : ''}

        <div class="alan" style="margin-bottom:14px">
          <label for="m-g-email">E-posta</label>
          <input id="m-g-email" name="email" type="email" autocomplete="username" required>
        </div>
        <div class="alan" style="margin-bottom:18px">
          <label for="m-g-sifre">Şifre</label>
          <input id="m-g-sifre" name="password" type="password" autocomplete="current-password" required>
        </div>

        <div id="m-giris-hata" class="hata-cubuk" role="alert" hidden></div>

        <button type="submit" class="dugme birincil blok buyuk" id="m-g-gir">Giriş Yap</button>

        <p class="alt" style="margin-top:18px;text-align:center;font-size:12px">
          Hesabınız yoksa yöneticinizden davet almanız gerekir.
        </p>
      </form>
    </div>`;

  const form = document.getElementById('m-giris-form');
  form.addEventListener('submit', async ev => {
    ev.preventDefault();
    const hataKutu = document.getElementById('m-giris-hata');
    if (hataKutu) {
      hataKutu.textContent = '';
      hataKutu.hidden = true;
    }
    const dugme = document.getElementById('m-g-gir');
    dugme.disabled = true;
    dugme.textContent = 'Giriş yapılıyor…';

    try {
      const sonuc = await Api.post('/giris', {
        email: form.email.value.trim(),
        password: form.password.value
      });
      if (!sonuc || !sonuc.token) {
        throw new Error('Sunucu yanıtı okunamadı. Tekrar deneyin.');
      }
      Oturum.ayarla(sonuc.token);
      Kullanici.veri = sonuc.user;
      mKullaniciIdSakla(sonuc.user);

      if (sonuc.user && sonuc.user.must_change_password) {
        sifreDegistirEkrani();
        return;
      }
      await acilisSonrasi();
    } catch (hata) {
      const hamMesaj = (hata && hata.message) || 'Giriş yapılamadı.';
      const mesaj = /token|undefined|null|Load failed|Failed to fetch|NetworkError/i.test(hamMesaj)
        ? 'Sunucuya ulaşılamadı. Bağlantınızı kontrol edip tekrar deneyin.'
        : hamMesaj;
      bildir(mesaj, 'hata');
      if (hataKutu) {
        hataKutu.textContent = mesaj;
        hataKutu.hidden = false;
      }
      const d2 = document.getElementById('m-g-gir');
      if (d2) {
        d2.disabled = false;
        d2.textContent = 'Giriş Yap';
      }
    }
  });

  setTimeout(() => {
    const inp = document.getElementById('m-g-email');
    if (inp) inp.focus();
  }, 50);
}

function sifreDegistirEkrani() {
  const kok = mKok();
  if (!kok) return;
  kok.innerHTML = `
    <div class="giris-sayfa">
      <form class="giris-kart" id="m-sifre-form" novalidate>
        <img class="giris-logo-img" src="icons/icon-512.png" alt="ÇATI Kurban" width="72" height="72">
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
        <button type="submit" class="dugme birincil blok buyuk">Kaydet ve Devam Et</button>
      </form>
    </div>`;

  document.getElementById('m-sifre-form').addEventListener('submit', async ev => {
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
      girisEkrani();
    } catch (hata) {
      bildir(hata.message, 'hata');
    }
  });
}

function mBekleyenEtiketId() {
  try {
    const id = sessionStorage.getItem('bekleyen_etiket_id');
    if (id) sessionStorage.removeItem('bekleyen_etiket_id');
    return id;
  } catch (e2) {
    return null;
  }
}

async function acilisSonrasi() {
  const etiketId = mEtiketId() || mBekleyenEtiketId();
  if (etiketId) {
    MobilDurum.geriSayfa = 'ana';
    await hisseDetayCiz(etiketId, 'ana');
  } else {
    await anaSayfaCiz();
  }
}

/* ============================================================
   Ana sayfa
   ============================================================ */

function cikisSor() {
  const sayi = mKuyrukSayisi();
  if (sayi <= 0) {
    gercekCikis(false);
    return;
  }
  const arka = Modal.ac(
    'Çıkış yap',
    `<p style="margin:0">Gönderilmemiş ${sayi} işlem var. Kuyruğu bırakırsanız işlemler bu cihazda kalır ve bir sonraki girişte gönderilebilir. Kuyruğu silerseniz bu işlemler kaybolur.</p>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>
     <button type="button" class="dugme birincil" id="m-cikis-birak">Kuyruğu bırakıp çık</button>
     <button type="button" class="dugme tehlike" id="m-cikis-sil">Kuyruğu silip çık</button>`
  );
  arka.querySelector('#m-cikis-birak').addEventListener('click', () => gercekCikis(false));
  arka.querySelector('#m-cikis-sil').addEventListener('click', () => gercekCikis(true));
}

async function gercekCikis(kuyruguSil) {
  const uid = MobilDurum.userId || mSonUserId();
  try { await Api.post('/cikis'); } catch (e2) { /* çevrimdışı çıkışta sorun değil */ }
  if (kuyruguSil && uid) Kuyruk.tumunuSil(uid);
  Modal.kapat();
  Oturum.temizle();
  MobilDurum.userId = null;
  MobilDurum.bolgeSecili = '';
  girisEkrani();
}

async function anaSayfaCiz() {
  const u = Kullanici.veri || {};
  const bekleyenSayi = mKuyrukSayisi();

  mCiz(`
    <div class="m-sayfa">
      ${mBaslikHtml('ÇATI Kurban - Mobil Takip', '', '<img class="m-logo" src="icons/icon-192.png" alt="" aria-hidden="true" width="34" height="34">')}
      <p class="m-hosgeldin soluk">${e(u.full_name || u.email || '')}${u.role ? ' · ' + e(u.role) : ''}</p>

      <button type="button" class="kart m-qr-karo m-qr-dugme" id="m-qr-okut" aria-label="QR okut ve hisse aç">
        <span class="kart-govde">
          <span class="m-qr-baslik">📷 QR Okut</span>
          <span class="m-qr-aciklama">Hisse etiketini telefon kamerası ile okutun. Kamera açılmazsa etiketteki QR'ı telefonun kamera uygulamasıyla okutun; bağlantı bu uygulamayı açar.</span>
        </span>
      </button>

      <section class="kart" aria-label="Küpe numarası ile hisse açma">
        <div class="kart-baslik">Küpe No ile Hisse Aç</div>
        <div class="kart-govde">
          <form id="m-elle-form" novalidate>
            <div class="alan" style="margin-bottom:12px">
              <label for="m-elle-kupe">Küpe No <span class="zorunlu">*</span></label>
              <input id="m-elle-kupe" name="kupe" type="text" autocomplete="off" autocapitalize="characters" placeholder="Örn. TR34-1234">
            </div>
            <div class="alan" style="margin-bottom:16px">
              <label for="m-elle-hisse">Hisse No <span class="zorunlu">*</span></label>
              <input id="m-elle-hisse" name="hisse_no" type="text" inputmode="numeric" autocomplete="off" placeholder="Örn. 2">
            </div>
            <button type="submit" class="dugme birincil blok buyuk" id="m-elle-ac">Hisseyi Aç</button>
          </form>
        </div>
      </section>

      <nav aria-label="Mobil bölümler">
        <button type="button" class="m-menu-satir" id="m-home-bolge">
          <span class="m-menu-yazi">
            <strong>Bölge Dağıtım Listem</strong>
            <span class="soluk kucuk-yazi" id="m-home-bolge-ad">Yükleniyor…</span>
          </span>
          <span class="m-menu-sayi" id="m-home-bolge-sayi">—</span>
        </button>
        <button type="button" class="m-menu-satir" id="m-home-bekleyen">
          <span class="m-menu-yazi"><strong>Bekleyen İşlemler</strong></span>
          <span class="rozet buyuk ${bekleyenSayi > 0 ? 'kirmizi' : 'gri'}" id="m-home-kuyruk">${bekleyenSayi}</span>
        </button>
      </nav>

      <button type="button" class="dugme blok buyuk" id="m-cikis" style="margin-top:16px">Çıkış Yap</button>
    </div>`);

  const form = mKok().querySelector('#m-elle-form');
  form.addEventListener('submit', ev => {
    ev.preventDefault();
    elleHisseAc();
  });
  const qrDugme = document.getElementById('m-qr-okut');
  if (qrDugme) qrDugme.addEventListener('click', mQrOkut);
  mKok().querySelector('#m-home-bolge').addEventListener('click', () => bolgeListesiCiz());
  mKok().querySelector('#m-home-bekleyen').addEventListener('click', () => bekleyenIslemlerCiz());
  mKok().querySelector('#m-cikis').addEventListener('click', () => cikisSor());

  // Bölge adı + sayısı (ağ yoksa yer tutucu kalır, ana sayfa yine açılır)
  (async () => {
    let bolgeAdi = (u.role === 'saha') ? 'Bölgem' : 'Tüm bölgeler';
    try {
      if (!MobilDurum.bolgeler.length) {
        const r = await Api.get('/bolgeler');
        MobilDurum.bolgeler = r.items || [];
      }
      const hedefId = (u.role === 'saha') ? u.region_id : MobilDurum.bolgeSecili;
      const b = MobilDurum.bolgeler.find(x => String(x.id) === String(hedefId || ''));
      if (b) bolgeAdi = b.name;
    } catch (e2) { /* adım yasak değil */ }

    const adElm = document.getElementById('m-home-bolge-ad');
    if (adElm) adElm.textContent = bolgeAdi;
    if (!Oturum.token()) return;

    try {
      const params = { boy: 1 };
      if (u.role !== 'saha' && MobilDurum.bolgeSecili) params.bolge = MobilDurum.bolgeSecili;
      const sonuc = await Api.get('/dagitim', params);
      const sayiElm = document.getElementById('m-home-bolge-sayi');
      if (sayiElm) sayiElm.textContent = String((sonuc.meta && sonuc.meta.toplam) || 0);
    } catch (e2) { /* çevrimdışı: sayı — kalır */ }
  })();
}

/* QR Okut: kamera destekleniyorsa tara.js katmanını açar; desteklenmiyorsa
   telefonun kamera uygulamasını önerir (kart metni de bu yedeğe uygundur). */
async function mQrOkut() {
  if (typeof KameraTara === 'undefined' || !KameraTara || typeof KameraTara.ac !== 'function') {
    bildir(MOBIL_QR_YEDEK_MESAJ, 'uyari');
    return;
  }
  if (KameraTara.destekKontrol()) {
    bildir(MOBIL_QR_YEDEK_MESAJ, 'uyari');
    return;
  }
  try {
    await KameraTara.ac();
  } catch (e2) {
    bildir(MOBIL_QR_YEDEK_MESAJ, 'uyari');
  }
}

/* tara.js başarılı okumada bu işlevi arar (masaüstünde hisseler.js'teki
   etiket penceresinin mobil karşılığı): hisse detayını açar. */
function etiketGoster(hisseId) {
  MobilDurum.geriSayfa = 'ana';
  return hisseDetayCiz(hisseId, 'ana');
}

async function elleHisseAc() {
  const kok = mKok();
  const form = kok.querySelector('#m-elle-form');
  const dugme = kok.querySelector('#m-elle-ac');
  const kupe = form.kupe.value.trim();
  const hisseMetni = form.hisse_no.value.trim();
  if (!kupe || !hisseMetni || !/^\d+$/.test(hisseMetni)) {
    bildir('Küpe no ve hisse no girin.', 'hata');
    return;
  }
  const hisseNo = Number(hisseMetni);
  dugme.disabled = true;
  dugme.textContent = 'Aranıyor…';

  function dugmeyiSifirla() {
    const d = document.getElementById('m-elle-ac');
    if (d) {
      d.disabled = false;
      d.textContent = 'Hisseyi Aç';
    }
  }

  try {
    // Küpe eşleştirmesi sunucuda normalize edilerek yapılır
    // ("2027-001" girdisi depodaki "2027-01" küpesini bulur).
    const sonuc = await Api.get('/mobil/ara', { kupe, hisse_no: hisseNo });
    const items = (sonuc && sonuc.items) || [];

    if (!items.length) {
      bildir('Hisse bulunamadı. QR kodu tekrar okutun.', 'hata');
      dugmeyiSifirla();
      return;
    }
    if (items.length === 1) {
      MobilDurum.geriSayfa = 'ana';
      await hisseDetayCiz(items[0].share_id || items[0].id, 'ana');
      return;
    }

    dugmeyiSifirla();
    elleCokluSecimGoster(items);
  } catch (hata) {
    if (hata.kod === 401) return;
    bildir(hata.message, 'hata');
    dugmeyiSifirla();
  }
}

/* Birden çok sonuç: küpe/hisse, müşteri, bölge ve dönem kartları; dokununca detaya gidilir */
function elleCokluSecimGoster(items) {
  const kartlar = items.map(h => `
      <div class="m-satir">
        <button type="button" class="m-satir-ana" data-share-id="${e(h.share_id || h.id || '')}" aria-label="Hisse detayını aç">
          <span class="m-satir-ust">
            <span class="m-mono m-kupe">${e(h.tag_no || '—')}</span>
            <span class="soluk">${e(h.share_no)}. hisse</span>
          </span>
          <span class="m-satir-musteri">${e(h.musteri || '—')}</span>
          <span class="m-satir-roz">
            <span class="rozet yesil">${e(h.bolge || '—')}</span>
            <span class="rozet mavi">${e(h.donem || '—')}</span>
          </span>
        </button>
      </div>`).join('');

  const arka = Modal.ac(
    'Birden çok hisse bulundu',
    `<p class="soluk" style="margin-top:0">Aynı küpe ve hisse no ile birden çok satılmış hisse bulundu. Doğru olanı seçin.</p>
     <div class="m-satirlar">${kartlar}</div>`,
    `<button type="button" class="dugme" data-kapat>Vazgeç</button>`
  );

  arka.addEventListener('click', ev => {
    const btn = ev.target.closest('[data-share-id]');
    if (!btn) return;
    const shareId = btn.dataset.shareId;
    Modal.kapat();
    MobilDurum.geriSayfa = 'ana';
    hisseDetayCiz(shareId, 'ana');
  });
}

/* ============================================================
   Hisse detay ekranı
   ============================================================ */

async function hisseDetayCiz(shareId, geriSayfa) {
  MobilDurum.geriSayfa = geriSayfa || MobilDurum.geriSayfa || 'ana';
  mCiz(`
    <div class="m-sayfa">
      ${mBaslikHtml('Hisse Detayı', 'Geri')}
      <div class="kart"><div class="yukleniyor">Yükleniyor…</div></div>
    </div>`);
  const geriBtn = document.getElementById('m-geri-dugme');
  if (geriBtn) geriBtn.addEventListener('click', mGeriGit);

  let h;
  try {
    const sonuc = await Api.get('/mobil/hisse/' + encodeURIComponent(shareId));
    h = sonuc.hisse || sonuc;
  } catch (hata) {
    if (hata.kod === 401) return;
    mCiz(`
      <div class="m-sayfa">
        ${mBaslikHtml('Hisse Detayı', 'Geri')}
        <div class="kart"><div class="bos-durum uyari-metin">${e(hata.message)}</div></div>
      </div>`);
    const b2 = document.getElementById('m-geri-dugme');
    if (b2) b2.addEventListener('click', mGeriGit);
    return;
  }

  let gecmis = false;
  if (typeof h.donem_dahil === 'boolean') {
    gecmis = !h.donem_dahil;
  } else {
    // Yedek desen: aktif dönemle karşılaştır (uç alanı dönmezse)
    try {
      const aktif = await Api.get('/donem/aktif');
      if (aktif.period && h.period_id) {
        gecmis = String(aktif.period.id) !== String(h.period_id);
      }
    } catch (e2) { /* dönem bilgisi yoksa kilitleme */ }
  }

  detayVerisiniCiz(h, gecmis, shareId);
}

function mGeriGit() {
  if (MobilDurum.geriSayfa === 'liste') bolgeListesiCiz();
  else anaSayfaCiz();
}

function mIletisimBar(H, h) {
  const isaretli = [];
  const wa = h.telefon ? Bicim.waTel(h.telefon) : null;

  if (wa) {
    const metin = encodeURIComponent('Merhaba ' + (h.alici || '') + ', ÇATI Kurban Organizasyonu ile ilgili sizinle iletişime geçiyoruz.');
    isaretli.push(`<a class="dugme buyuk m-iletisim-dugme" href="https://wa.me/${wa}?text=${metin}" target="_blank" rel="noopener">💬 WhatsApp</a>`);
  } else {
    isaretli.push('<button type="button" class="dugme buyuk m-iletisim-dugme" disabled>WhatsApp</button>');
  }

  if (wa) {
    isaretli.push(`<a class="dugme buyuk m-iletisim-dugme" href="sms:+${wa}">✉️ SMS</a>`);
  } else {
    isaretli.push('<button type="button" class="dugme buyuk m-iletisim-dugme" disabled>SMS</button>');
  }

  if (h.adres) {
    const harita = 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(h.adres);
    isaretli.push(`<a class="dugme buyuk m-iletisim-dugme" href="${e(harita)}" target="_blank" rel="noopener">📍 Haritada Aç</a>`);
  } else {
    isaretli.push('<button type="button" class="dugme buyuk m-iletisim-dugme" disabled>Haritada Aç</button>');
  }
  return isaretli.join('');
}

function detayVerisiniCiz(h, gecmis, shareId) {
  const hisseId = h.id || shareId;
  const odemeDurumu = h.payment_status || mOdemeDurumuHesapla(h.price, h.paid_amount);
  const odemeTamam = odemeDurumu === 'Odendi';
  const kilitli = gecmis || MobilDurum.gonderiliyor;
  const telHref = mTelHref(h.telefon);

  const odemeGovde = odemeTamam ? '<p class="m-tamam basarili-metin">Ödeme tamam.</p>' : `
      <button type="button" class="dugme birincil blok buyuk" id="m-od-ac" ${gecmis ? 'disabled' : ''}>Ödeme Al</button>
      <div id="m-od-alan" hidden>
      <form id="m-odeme-form" novalidate>
        <div class="alan" style="margin-bottom:12px">
          <label for="m-od-tutar">Tutar (₺) <span class="zorunlu">*</span></label>
          <input id="m-od-tutar" name="amount" type="text" inputmode="decimal" autocomplete="off" ${gecmis ? 'disabled' : ''}>
        </div>
        <div class="alan" style="margin-bottom:12px">
          <label for="m-od-yontem">Yöntem</label>
          <select id="m-od-yontem" name="method" ${gecmis ? 'disabled' : ''}>
            ${MOBIL_ODEME_YONTEMLERI.map(([v, etiket]) => `<option value="${e(v)}">${e(etiket)}</option>`).join('')}
          </select>
        </div>
        <div class="alan" style="margin-bottom:16px">
          <label for="m-od-aciklama">Açıklama</label>
          <input id="m-od-aciklama" name="description" type="text" maxlength="255" ${gecmis ? 'disabled' : ''}>
        </div>
        <button type="submit" class="dugme birincil blok buyuk m-kilit" id="m-od-kaydet" ${kilitli ? 'disabled' : ''}>Ödemeyi Kaydet</button>
      </form>
      </div>`;

  const teslimGovde = h.teslim ? `
      <dl class="m-ozet-listesi">
        <dt>Teslim alan</dt><dd>${e(h.teslim.recipient || '—')}</dd>
        <dt>Tarih</dt><dd>${Bicim.tarihSaat(h.teslim.delivered_at)}</dd>
        <dt>Yöntem</dt><dd>${e((MOBIL_TESLIM_YONTEMLERI.find(y => y[0] === h.teslim.method) || [])[1] || h.teslim.method || '—')}</dd>
      </dl>`
    : `
      <form id="m-teslim-form" novalidate>
        <div class="alan" style="margin-bottom:12px">
          <label for="m-tes-alici">Teslim alan kişinin adı <span class="zorunlu">*</span></label>
          <input id="m-tes-alici" name="recipient" type="text" value="${e(h.alici || '')}" ${gecmis ? 'disabled' : ''}>
        </div>
        <div class="alan" style="margin-bottom:12px">
          <label for="m-tes-yontem">Yöntem</label>
          <select id="m-tes-yontem" name="method" ${gecmis ? 'disabled' : ''}>
            ${MOBIL_TESLIM_YONTEMLERI.map(([v, etiket]) => `<option value="${e(v)}">${e(etiket)}</option>`).join('')}
          </select>
        </div>
        <div class="alan" style="margin-bottom:16px">
          <label for="m-tes-not">Not</label>
          <input id="m-tes-not" name="note" type="text" ${gecmis ? 'disabled' : ''}>
        </div>
        <button type="submit" class="dugme birincil blok buyuk m-kilit" id="m-tes-kaydet" ${kilitli ? 'disabled' : ''}>Teslim Et</button>
        <p class="ipucu" style="margin-top:10px">Teslim kaydı geri alınamaz ve hisse “Teslim Edildi” olarak kapanır.</p>
      </form>`;

  mCiz(`
    <div class="m-sayfa m-sayfa-detay">
      ${mBaslikHtml('Hisse Detayı', 'Geri')}
      ${gecmis ? '<div class="uyari-cubuk" role="status">Geçmiş dönem görüntüleniyor — düzenleme kapalı.</div>' : ''}

      <section class="kart" aria-label="Hisse kimliği">
        <div class="kart-govde">
          <div style="display:flex;align-items:baseline;gap:10px;flex-wrap:wrap">
            <span style="font-size:28px;font-weight:800;line-height:1.1;font-variant-numeric:tabular-nums">${e(mKesimSirasiMetni(h.kesim_sirasi))}</span>
            <span class="soluk">Kesim Sırası</span>
            <span class="sag soluk" style="font-weight:600">Hisse ${e(mHisseYazisi(h))}</span>
          </div>
          <div class="m-kimlik-ad" style="margin-top:8px">${e(h.alici || '—')}</div>
          <dl class="m-ozet-listesi">
            <dt>Adres</dt><dd>${h.adres ? e(h.adres) : 'Adres yok'}</dd>
            <dt>Telefon</dt><dd>${h.telefon ? `<a href="${e(telHref)}">${e(Bicim.telefon(h.telefon))}</a>` : 'Telefon yok'}</dd>
          </dl>
        </div>
      </section>

      <section class="kart" aria-label="Ödeme bilgisi">
        <div class="kart-baslik">Ödeme <span class="sag">${mOdemeRozet(odemeDurumu)}</span></div>
        <div class="kart-govde">
          ${odemeGovde}
        </div>
      </section>

      <section class="kart" aria-label="Teslim bilgisi">
        <div class="kart-baslik">Teslim</div>
        <div class="kart-govde">${teslimGovde}</div>
      </section>
    </div>
    <div class="m-iletisim-bar" role="group" aria-label="İletişim">${mIletisimBar(hisseId, h)}</div>`);

  const kok = mKok();
  kok.querySelector('#m-geri-dugme').addEventListener('click', mGeriGit);

  const odemeAcBtn = kok.querySelector('#m-od-ac');
  const odemeAlan = kok.querySelector('#m-od-alan');
  if (odemeAcBtn && odemeAlan) {
    odemeAcBtn.addEventListener('click', () => {
      odemeAlan.hidden = !odemeAlan.hidden;
      odemeAcBtn.textContent = odemeAlan.hidden ? 'Ödeme Al' : 'Vazgeç';
      if (!odemeAlan.hidden) {
        const tutarInput = kok.querySelector('#m-od-tutar');
        if (tutarInput) tutarInput.focus();
      }
    });
  }

  const odemeForm = kok.querySelector('#m-odeme-form');
  if (odemeForm) {
    odemeForm.addEventListener('submit', async ev => {
      ev.preventDefault();
      if (gecmis) return;
      const tutar = mTutarParse(odemeForm.amount.value);
      if (!(tutar > 0)) { bildir('Geçerli bir tutar girin.', 'hata'); return; }
      // Kalan tutar üst sınırı istemcide gösterilmez; sunucu doğrulaması yeterli.

      const dugme = kok.querySelector('#m-od-kaydet');
      dugme.disabled = true;
      dugme.textContent = 'Kaydediliyor…';
      try {
        const sonuc = await kaydetVeyaKuyruga('odeme', hisseId, {
          amount: mYuvarla(tutar),
          method: odemeForm.method.value,
          description: odemeForm.description.value.trim()
        }, mEtiketMetni(h));

        if (sonuc.tur === 'kuyruk') {
          // Çevrimdışı görünüm: yerel kopyayı iyimser güncelle, sunucu sonra kesinleştirir
          h.paid_amount = mYuvarla(Number(h.paid_amount || 0) + tutar);
          h.kalan = mYuvarla(Math.max(0, Number(h.price || 0) - h.paid_amount));
          h.payment_status = mOdemeDurumuHesapla(h.price, h.paid_amount);
          detayVerisiniCiz(h, gecmis, shareId);
          return;
        }
        bildir('Ödeme kaydedildi.');
        await hisseDetayCiz(hisseId, MobilDurum.geriSayfa);
      } catch (hata) {
        if (hata.kod === 401) return;
        bildir(hata.message, 'hata');
        mAlanHatalariGoster(odemeForm, hata.alanlar);
        const d2 = document.getElementById('m-od-kaydet');
        if (d2) { d2.disabled = false; d2.textContent = 'Ödemeyi Kaydet'; }
      }
    });
  }

  const teslimForm = kok.querySelector('#m-teslim-form');
  if (teslimForm) {
    teslimForm.addEventListener('submit', async ev => {
      ev.preventDefault();
      if (gecmis) return;
      const recipient = teslimForm.recipient.value.trim();
      if (!recipient) { bildir('Teslim alan kişinin adı zorunludur.', 'hata'); return; }

      const dugme = kok.querySelector('#m-tes-kaydet');
      dugme.disabled = true;
      dugme.textContent = 'Kaydediliyor…';
      try {
        const sonuc = await kaydetVeyaKuyruga('teslim', hisseId, {
          recipient,
          method: teslimForm.method.value,
          note: teslimForm.note.value.trim()
        }, mEtiketMetni(h));

        if (sonuc.tur === 'kuyruk') {
          h.teslim = { recipient, delivered_at: new Date().toISOString(), method: teslimForm.method.value };
          h.asama = 'TeslimEdildi';
          h.asama_etiket = 'Teslim Edildi';
          detayVerisiniCiz(h, gecmis, shareId);
          return;
        }
        bildir('Teslim kaydedildi.');
        await hisseDetayCiz(hisseId, MobilDurum.geriSayfa);
      } catch (hata) {
        if (hata.kod === 401) return;
        bildir(hata.message, 'hata');
        mAlanHatalariGoster(teslimForm, hata.alanlar);
        const d2 = document.getElementById('m-tes-kaydet');
        if (d2) { d2.disabled = false; d2.textContent = 'Teslim Et'; }
      }
    });
  }
}

/* ============================================================
   Bölge dağıtım listesi ekranı
   ============================================================ */

async function bolgeListesiCiz() {
  const u = Kullanici.veri || {};
  const sahaMi = u.role === 'saha';
  let sonSayi = 0;
  let asamaListesi = MOBIL_ASAMALAR.map(([kod, ad]) => ({ kod, etiket: ad }));
  let listeNo = 0;

  mCiz(`
    <div class="m-sayfa">
      ${mBaslikHtml('Bölge Dağıtım Listem', 'Ana sayfa')}
      <div class="m-filtre">
        <div class="m-filtre-satir">
          ${sahaMi
            ? `<span class="rozet buyuk yesil" id="m-filtre-bolge-rozet">Bölgem yükleniyor…</span>`
            : `<label class="m-filtre-etiket" for="m-filtre-bolge">Bölge
                 <select id="m-filtre-bolge" class="m-filtre-select">
                   <option value="">Tüm bölgeler</option>
                 </select></label>`}
          <span class="sag-gap"></span>
          <span class="soluk kucuk-yazi" id="m-liste-sayi">Yükleniyor…</span>
          <button type="button" class="dugme kucuk" id="m-liste-excel" disabled>↓ Excel</button>
        </div>
        <div class="alan" style="margin-top:10px">
          <label class="sr-only" for="m-liste-ara">Küpe, müşteri veya hisse ara</label>
          <input id="m-liste-ara" type="search" inputmode="search" autocomplete="off"
                 placeholder="Küpe, müşteri veya hisse no ara…" value="${e(MobilDurum.arama)}">
        </div>
        <div class="m-cipler" id="m-liste-cipler" role="group" aria-label="Aşama filtresi"></div>
      </div>
      <div id="m-liste-govde"><div class="kart"><div class="yukleniyor">Yükleniyor…</div></div></div>
    </div>`);

  const kok = mKok();
  kok.querySelector('#m-geri-dugme').addEventListener('click', () => anaSayfaCiz());

  function cipleriCiz() {
    const kutu = kok.querySelector('#m-liste-cipler');
    if (!kutu) return;
    const hepsi = [{ kod: '', etiket: 'Tümü' }, ...asamaListesi];
    kutu.innerHTML = hepsi.map(a =>
      `<button type="button" class="m-cip${MobilDurum.asamaSecili === a.kod ? ' aktif' : ''}" data-asama="${e(a.kod)}" aria-pressed="${MobilDurum.asamaSecili === a.kod}">${e(a.etiket)}</button>`
    ).join('');
  }
  cipleriCiz();

  kok.querySelector('#m-liste-cipler').addEventListener('click', ev => {
    const btn = ev.target.closest('[data-asama]');
    if (!btn) return;
    MobilDurum.asamaSecili = btn.dataset.asama;
    cipleriCiz();
    listele();
  });

  const araGiris = kok.querySelector('#m-liste-ara');
  araGiris.addEventListener('input', mDebounce(ev => {
    MobilDurum.arama = ev.target.value;
    listele();
  }, 300));

  if (!sahaMi) {
    kok.querySelector('#m-filtre-bolge').addEventListener('change', ev => {
      MobilDurum.bolgeSecili = ev.target.value;
      listele();
    });
  }

  kok.querySelector('#m-liste-excel').addEventListener('click', excelIndir);

  async function listele() {
    const benimNo = ++listeNo;
    const govde = document.getElementById('m-liste-govde');
    const sayiElm = document.getElementById('m-liste-sayi');
    const excelBtn = document.getElementById('m-liste-excel');
    if (!govde) return;
    govde.innerHTML = '<div class="kart"><div class="yukleniyor">Yükleniyor…</div></div>';
    if (sayiElm) sayiElm.textContent = 'Yükleniyor…';
    if (excelBtn) excelBtn.disabled = true;

    const params = { boy: 200 };
    const q = (MobilDurum.arama || '').trim();
    if (q) params.q = q;
    if (MobilDurum.asamaSecili) params.asama = MobilDurum.asamaSecili;
    if (!sahaMi && MobilDurum.bolgeSecili) params.bolge = MobilDurum.bolgeSecili;

    try {
      let sonuc = await Api.get('/dagitim', params);
      if (benimNo !== listeNo) return;
      let items = sonuc.items || [];

      // Hisse no araması: sunucu q'su yalnız küpe/müşteride arar;
      // yalnız rakam girildiyse bölge listesinde hisse no eşleştir.
      if (q && !items.length && /^\d+$/.test(q)) {
        const yedekParams = { boy: 200 };
        if (MobilDurum.asamaSecili) yedekParams.asama = MobilDurum.asamaSecili;
        if (!sahaMi && MobilDurum.bolgeSecili) yedekParams.bolge = MobilDurum.bolgeSecili;
        try {
          const yedek = await Api.get('/dagitim', yedekParams);
          if (benimNo !== listeNo) return;
          items = (yedek.items || []).filter(h => String(h.share_no) === q);
        } catch (e2) { /* ilk sonuç (boş) korunur */ }
      }

      if (q) {
        const qn = trKucuk(q);
        items = items.filter(h =>
          trKucuk(String(h.tag_no || '')).includes(qn)
          || trKucuk(String(h.musteri || '')).includes(qn)
          || String(h.share_no) === q
        );
      }

      // Mobil sıralama istemcide: kesim sırası artan (sırasızlar sonda), sonra etiket
      items = mKesimSirasiSirala(items);

      sonSayi = items.length;
      if (sayiElm) sayiElm.textContent = items.length + ' hisse';
      if (excelBtn) excelBtn.disabled = items.length === 0;

      if (!items.length) {
        govde.innerHTML = '<div class="kart"><div class="bos-durum">Hisse bulunamadı.</div></div>';
        return;
      }

      govde.innerHTML = '<div class="m-satirlar">' + items.map(h => `
          <div class="m-satir">
            <button type="button" class="m-satir-ana" data-ac="${e(h.id)}" aria-label="Hisse detayını aç">
              <span class="m-satir-ust">
                <span style="font-size:22px;font-weight:800;line-height:1.1;font-variant-numeric:tabular-nums">${e(mKesimSirasiMetni(h.kesim_sirasi))}</span>
                <span class="soluk">Hisse ${e(mHisseYazisi(h))}</span>
                <span style="margin-left:auto">${mTeslimRozet(h)}</span>
              </span>
              <span class="m-satir-musteri">${e(h.musteri || '—')}</span>
              <span class="soluk" title="${e(h.adres || '')}" style="display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${e(h.adres || '—')}</span>
              <span>${h.telefon ? e(Bicim.telefon(h.telefon)) : '—'}</span>
            </button>
            <button type="button" class="dugme m-satir-qr" data-qr="${e(h.id)}" aria-label="QR kodu göster" title="QR kodu">QR</button>
          </div>`).join('') + '</div>';
    } catch (hata) {
      if (hata.kod === 401) return;
      if (benimNo !== listeNo) return;
      sonSayi = 0;
      if (sayiElm) sayiElm.textContent = '0 hisse';
      if (excelBtn) excelBtn.disabled = true;
      govde.innerHTML = `<div class="kart"><div class="bos-durum uyari-metin">${e(hata.message)}</div></div>`;
    }
  }

  async function excelIndir() {
    const btn = document.getElementById('m-liste-excel');
    if (btn && btn.disabled) return;
    if (btn) { btn.disabled = true; btn.textContent = 'İndiriliyor…'; }
    try {
      const p = new URLSearchParams();
      if (sahaMi && u.region_id) p.set('bolge', u.region_id);
      if (!sahaMi && MobilDurum.bolgeSecili) p.set('bolge', MobilDurum.bolgeSecili);
      const sorgu = p.toString();
      // Api.get JSON bekler; XLSX blob için hisseler.js QR desenindeki gibi fetch
      const yanit = await fetch(API_KOK + '/mobil/dagitim-excel' + (sorgu ? '?' + sorgu : ''), {
        headers: {
          'Authorization': 'Bearer ' + Oturum.token(),
          'Accept': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        }
      });
      if (!yanit.ok) {
        let mesaj = 'Excel indirilemedi.';
        try {
          const veri = await yanit.json();
          if (veri && veri.error) mesaj = veri.error;
        } catch (e2) { /* JSON değil */ }
        throw new Error(mesaj);
      }
      const blob = await yanit.blob();
      const simdi = new Date();
      const damga = simdi.getFullYear()
        + String(simdi.getMonth() + 1).padStart(2, '0')
        + String(simdi.getDate()).padStart(2, '0');
      // Dosya adı: sunucunun Content-Disposition değeri; yoksa yerel damga (.xlsx)
      let dosyaAdi = 'dagitim-' + damga + '.xlsx';
      const cd = yanit.headers.get('Content-Disposition') || '';
      const cdEslesme = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(cd);
      if (cdEslesme && cdEslesme[1]) {
        try { dosyaAdi = decodeURIComponent(cdEslesme[1].trim()); } catch (e2) { dosyaAdi = cdEslesme[1].trim(); }
      }
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = dosyaAdi;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(a.href);
      bildir('Excel indirildi.');
    } catch (hata) {
      if (hata && hata.kod === 401) return;
      bildir((hata && hata.message) || 'Excel indirilemedi.', 'hata');
    } finally {
      const b2 = document.getElementById('m-liste-excel');
      if (b2) { b2.disabled = sonSayi === 0; b2.textContent = '↓ Excel'; }
    }
  }

  kok.querySelector('#m-liste-govde').addEventListener('click', ev => {
    const qrBtn = ev.target.closest('[data-qr]');
    if (qrBtn) {
      etiketGosterMobil(qrBtn.dataset.qr);
      return;
    }
    const anaBtn = ev.target.closest('[data-ac]');
    if (anaBtn) {
      MobilDurum.geriSayfa = 'liste';
      hisseDetayCiz(anaBtn.dataset.ac, 'liste');
    }
  });

  // Aşama chipleri: GET /dagitim/asamalar (hata durumunda yerel liste kalır)
  (async () => {
    try {
      const r = await Api.get('/dagitim/asamalar');
      if (r.items && r.items.length) {
        asamaListesi = r.items;
        cipleriCiz();
      }
    } catch (e2) { /* yerel liste yeterli */ }
  })();

  // Bölgeler: saha rozeti kilitli, diğer roller select doldurur
  (async () => {
    try {
      if (!MobilDurum.bolgeler.length) {
        const r = await Api.get('/bolgeler');
        MobilDurum.bolgeler = trSirala(r.items || [], 'name');
      }
      if (sahaMi) {
        const b = MobilDurum.bolgeler.find(x => String(x.id) === String(u.region_id || ''));
        const rozet = document.getElementById('m-filtre-bolge-rozet');
        if (rozet) rozet.textContent = 'Bölgem: ' + (b ? b.name : '—');
      } else {
        const sec = document.getElementById('m-filtre-bolge');
        if (sec) {
          sec.innerHTML = '<option value="">Tüm bölgeler</option>' + MobilDurum.bolgeler.map(b =>
            `<option value="${e(b.id)}"${String(b.id) === String(MobilDurum.bolgeSecili) ? ' selected' : ''}>${e(b.name)}</option>`
          ).join('');
        }
      }
    } catch (e3) {
      if (sahaMi) {
        const rozet = document.getElementById('m-filtre-bolge-rozet');
        if (rozet) rozet.textContent = 'Bölgem';
      }
    }
  })();

  await listele();
}

/* ---------------- Mobil etiket modalı (hisseler.js deseni) ---------------- */

async function etiketGosterMobil(hisseId) {
  const arka = Modal.ac('Hisse QR Etiketi', '<div class="yukleniyor">Yükleniyor…</div>');
  try {
    const sonuc = await Api.get('/mobil/hisse/' + encodeURIComponent(hisseId));
    const h = sonuc.hisse || sonuc;

    let qrSrc = '';
    try {
      const yanit = await fetch(API_KOK + '/etiket/' + encodeURIComponent(hisseId) + '/qr.png', {
        headers: { 'Authorization': 'Bearer ' + Oturum.token() }
      });
      if (yanit.ok) qrSrc = URL.createObjectURL(await yanit.blob());
    } catch (e2) { /* QR alınamazsa bilgi yine gösterilir */ }

    const link = new URL('mobil.html?etiket=' + encodeURIComponent(hisseId), location.href).href;

    arka.querySelector('.modal-govde').innerHTML = `
      <div class="qr-pencere">
        <div class="qr-baslik m-mono">${e(h.tag_no || '—')} / ${e(h.share_no)}. hisse</div>
        <div class="soluk" style="margin-bottom:4px">${e(h.asama_etiket || mAsamaEtiket(h.asama))}</div>
        ${qrSrc
          ? `<img class="qr-gorsel" src="${qrSrc}" alt="Hisse QR kodu">`
          : '<div class="qr-yok">QR görseli yüklenemedi. Pencereyi kapatıp yeniden deneyin.</div>'}
        <div class="qr-link-satir">
          <input id="m-qr-link" type="text" readonly value="${e(link)}" aria-label="Mobil etiket bağlantısı">
          <button type="button" class="dugme birincil" id="m-qr-kopyala">Linki kopyala</button>
        </div>
        <p class="ipucu" style="margin:0">Telefon kamerasıyla QR'ı okutun; bağlantı bu hissenin mobil detayını açar.</p>
      </div>`;

    arka.querySelector('#m-qr-kopyala').addEventListener('click', async () => {
      try {
        if (navigator.clipboard && window.isSecureContext) {
          await navigator.clipboard.writeText(link);
        } else {
          const alan = arka.querySelector('#m-qr-link');
          alan.select();
          const tamam = document.execCommand('copy');
          if (!tamam) throw new Error('kopyalanamadı');
        }
        bildir('Bağlantı kopyalandı.');
      } catch (e2) {
        bildir('Bağlantı kopyalanamadı; yazıyı elle seçip kopyalayın.', 'uyari');
      }
    });
  } catch (hata) {
    if (hata.kod === 401) {
      Modal.kapat();
      return;
    }
    arka.querySelector('.modal-govde').innerHTML = `<p class="uyari-metin">${e(hata.message)}</p>`;
  }
}

/* ============================================================
   Bekleyen işlemler ekranı
   ============================================================ */

async function bekleyenIslemlerCiz() {
  mCiz(`
    <div class="m-sayfa">
      ${mBaslikHtml('Bekleyen İşlemler', 'Ana sayfa')}
      <div class="m-baglanti-bar">
        <span class="soluk">Bağlantı:</span> ${mBaglantiHtml()}
        <span class="soluk kucuk-yazi" id="m-kuyruk-bilgi"></span>
      </div>
      <div id="m-bekleyen-liste"></div>
      <div class="m-alt-sabit">
        <button type="button" class="dugme birincil blok buyuk m-kilit" id="m-bekleyen-gonder">Şimdi Gönder</button>
      </div>
    </div>`);

  const geriBtn = document.getElementById('m-geri-dugme');
  if (geriBtn) geriBtn.addEventListener('click', () => anaSayfaCiz());
  const gonderBtn = document.getElementById('m-bekleyen-gonder');
  if (gonderBtn) {
    gonderBtn.addEventListener('click', async () => {
      await senkronBaslat();
      if (document.getElementById('m-bekleyen-liste')) listeCiz();
    });
  }

  function listeCiz() {
    const kutu = document.getElementById('m-bekleyen-liste');
    if (!kutu) return;
    const liste = Kuyruk.oku(MobilDurum.userId);
    const bilgi = document.getElementById('m-kuyruk-bilgi');
    if (bilgi) bilgi.textContent = liste.length ? liste.length + ' işlem kuyrukta' : '';

    if (!liste.length) {
      kutu.innerHTML = '<div class="kart"><div class="bos-durum">Bekleyen işlem yok.</div></div>';
    } else {
      kutu.innerHTML = liste.map(k => {
        const rozetSinif = { bekliyor: 'turuncu', hata: 'kirmizi', atlandi: 'gri' }[k.durum] || 'gri';
        const rozetMetin = { bekliyor: 'Bekliyor', hata: 'Hata', atlandi: 'Atlandı' }[k.durum] || k.durum;
        const ozet = k.ozet || kuyrukOzet(k.tur, k.govde || {});
        let alt = '';
        if (k.durum === 'hata') {
          alt = `
            ${k.hataMetni ? `<p class="uyari-metin m-hata-metin">${e(k.hataMetni)}</p>` : ''}
            <div class="dugme-grup">
              <button type="button" class="dugme m-kilit" data-tekrar="${e(k.clientRequestId)}">Tekrar Dene</button>
              <button type="button" class="dugme tehlike m-kilit" data-sil="${e(k.clientRequestId)}">Sil</button>
            </div>`;
        } else if (k.hataMetni) {
          alt = `<p class="soluk kucuk-yazi" style="margin:6px 0 0">Son deneme: ${e(k.hataMetni)}</p>`;
        }
        return `
          <div class="kart m-kuyruk-kart">
            <div class="kart-govde">
              <div class="satir aralik">
                <strong>${e(MOBIL_TUR_AD[k.tur] || k.tur)} · ${e(k.etiket || k.shareId || '')}</strong>
                <span class="rozet ${rozetSinif}">${e(rozetMetin)}</span>
              </div>
              <p class="m-kuyruk-ozet">${e(ozet)}</p>
              <p class="soluk kucuk-yazi" style="margin:0">${Bicim.tarihSaat(k.olusturmaZamani)}</p>
              ${alt}
            </div>
          </div>`;
      }).join('');
    }
    if (MobilDurum.gonderiliyor) mSenkronKilidi(true);
    else mBaglantiGuncelle();
  }

  const listeKutu = document.getElementById('m-bekleyen-liste');
  listeKutu.addEventListener('click', async ev => {
    const silBtn = ev.target.closest('[data-sil]');
    if (silBtn) {
      const ok = await Modal.onay(
        'Kaydı sil',
        'Bu gönderilmemiş işlem kuyruktan silinsin mi? İşlem kaybolur.',
        'Sil', true
      );
      if (!ok) return;
      Kuyruk.sil(MobilDurum.userId, silBtn.dataset.sil);
      listeCiz();
      return;
    }
    const tekrarBtn = ev.target.closest('[data-tekrar]');
    if (tekrarBtn) {
      Kuyruk.guncelle(MobilDurum.userId, tekrarBtn.dataset.tekrar, {
        durum: 'bekliyor', hataMetni: null
      });
      listeCiz();
      await senkronBaslat();
      if (document.getElementById('m-bekleyen-liste') && Oturum.token()) bekleyenIslemlerCiz();
    }
  });

  listeCiz();
  mBaglantiGuncelle();
}

/* ============================================================
   Uygulama kabuğu + başlatma (core.js 401'inde burası çağrılır)
   ============================================================ */

const Mobil = {
  baslat: null,
  girisEkrani,
  anaSayfa: anaSayfaCiz,
  hisseDetay: hisseDetayCiz,
  bolgeListesi: bolgeListesiCiz,
  bekleyenler: bekleyenIslemlerCiz
};

const Uygulama = {
  girisEkrani: () => girisEkrani()
};

async function mobilBaslat() {
  if (Oturum.token()) {
    try {
      const r = await Api.get('/ben');
      Kullanici.veri = r.user;
      mKullaniciIdSakla(r.user);
      if (r.user && r.user.must_change_password) {
        sifreDegistirEkrani();
        return;
      }
      await acilisSonrasi();
      return;
    } catch (hata) {
      if (hata.kod === 0) {
        // Çevrimdışı açılış: jeton hâlâ duruyor; saklı genel profille ana sayfa
        const sakli = mSakliKullanici();
        if (sakli && sakli.id) {
          Kullanici.veri = sakli;
          MobilDurum.userId = sakli.id;
          await acilisSonrasi();
          return;
        }
      }
      Oturum.temizle();
      girisEkrani();
      return;
    }
  }
  // Kalıcı kullanıcı kimliği kuyruk sayısını giriş ekranında gösterebilir
  MobilDurum.userId = mSonUserId();
  girisEkrani();
}
Mobil.baslat = mobilBaslat;

/* ---------------- Service Worker kaydı ---------------- */

async function mobilSwKayit() {
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return;
  try {
    // İlk kayıtta açılış sınaması SW betiğini HTML ile karşılayabilir
    // (MIME hatası); çerez oturduktan sonra yeniden dene.
    let reg;
    const beklemeler = [2000, 5000, 10000, 20000];
    for (let deneme = 0; deneme <= beklemeler.length && !reg; deneme++) {
      try {
        reg = await navigator.serviceWorker.register('./sw.js');
      } catch (e2) {
        if (deneme === beklemeler.length) throw e2;
        await new Promise((r) => setTimeout(r, beklemeler[deneme]));
      }
    }
    let guncellemeIstendi = false;
    let yenidenYuklendi = false;

    // Yalnızca kullanıcı düğmeye bastıysa yenile; install'daki
    // skipWaiting'in claim'i kendiliğinden sayfayı yenilemesin.
    // controllerchange işleyicisi yenilemeyi bir kez yapar.
    navigator.serviceWorker.addEventListener('controllerchange', () => {
      if (!guncellemeIstendi || yenidenYuklendi) return;
      yenidenYuklendi = true;
      window.location.reload();
    });

    const barGoster = () => {
      if (MobilDurum.swHaberVerildi) return;
      const bar = document.getElementById('m-guncelle-bar');
      const dugme = document.getElementById('m-guncelle-btn');
      if (!bar) return;
      MobilDurum.swHaberVerildi = true;
      bar.hidden = false;
      bar.style.display = 'flex';
      if (dugme && !dugme.dataset.baglanti) {
        dugme.dataset.baglanti = '1';
        dugme.addEventListener('click', () => {
          // Kuyruk localStorage'da saklanır; yenileme onu silmez.
          // Düğme kuyruk varken de çalışır; ayrıca onay sorulmaz.
          guncellemeIstendi = true;
          if (reg.waiting) {
            reg.waiting.postMessage({ type: 'SKIP_WAITING' });
          } else {
            yenidenYuklendi = true;
            window.location.reload();
          }
        });
      }
    };

    // Kayıt sırasında bekleyen SW varsa kalıcı çubuğu göster
    // (eski toast bildirisi yerine tek çubuk; çift bildirim yok).
    if (reg.waiting) barGoster();
    reg.addEventListener('updatefound', () => {
      const yeni = reg.installing;
      if (!yeni) return;
      yeni.addEventListener('statechange', () => {
        // install'daki skipWaiting nedeniyle waiting anı kısa sürebilir;
        // installed + mevcut controller, güncelleme hazır demektir.
        if (yeni.state === 'installed' && navigator.serviceWorker.controller) barGoster();
      });
    });
  } catch (e2) { /* SW yoksa uygulama yine çalışır */ }
}

/* ---------------- Tarayıcı başlatma (node'da atlanır) ---------------- */

if (typeof window !== 'undefined' && typeof document !== 'undefined') {
  window.addEventListener('DOMContentLoaded', () => {
    mobilBaslat().catch(hata => {
      const kok = document.getElementById('kok');
      if (kok) {
        kok.innerHTML =
          `<div class="giris-sayfa"><div class="giris-kart">
             <h1>Başlatılamadı</h1>
             <p class="alt">${e(hata.message)}</p>
             <button class="dugme birincil blok buyuk" onclick="location.reload()">Tekrar Dene</button>
           </div></div>`;
      }
    });
  });
  window.addEventListener('load', () => { mobilSwKayit(); });
  window.addEventListener('online', mCevrimiciDegisti);
  window.addEventListener('offline', () => mBaglantiGuncelle());
}

/* ---------------- Node testi için dışa aktarım (tarayıcıda etkisiz) ---------------- */

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {
    Kuyruk,
    kuyrukAnahtari,
    kuyrukSenkronEt,
    kuyrukOzet,
    mobilUuidUret,
    mobilUcu,
    mKesimSirasiSayi,
    mKesimSirasiMetni,
    mKesimSirasiSirala,
    mHisseYazisi,
    mTeslimRozet,
    mTelHref
  };
}
