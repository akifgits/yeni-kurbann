/* ============================================================
   ÇATI Kurban — kamerayla etiket tarama (web içi)
   Tarayıcının kendi kamerasını kullanır; harici kod yok.
   Okunan kod bizim etiket adresimiz ise etiketi açar,
   değilse yalnız gösterir, hiçbir yere yönlendirmez.
   ============================================================ */
'use strict';

const KameraTara = {
  akis: null,      // MediaStream
  cerceve: 0,      // requestAnimationFrame kimliği
  mesgul: false,   // tek seferde tek çözümleme
  bitti: false,
  dedektor: null,

  destekKontrol() {
    if (!window.isSecureContext) return 'guvenliBaglantiYok';
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return 'kameraApiYok';
    // BarcodeDetector yoksa canlı yedek QrOku ile yapılır (iOS Safari).
    if (!('BarcodeDetector' in window) && !this.qrOkuVarMi()) return 'apiYok';
    return '';
  },

  /** Saf JS çözücü yüklü mü? */
  qrOkuVarMi() {
    return typeof QrOku !== 'undefined' && QrOku
      && typeof QrOku.goruntuVerisiCoz === 'function';
  },

  /** Fotoğraf yedeği hangi yolla okunabilir? 'barcode' | 'qr-oku' | '' */
  fotoYolu() {
    if ('BarcodeDetector' in window) return 'barcode';
    if (this.qrOkuVarMi()) return 'qr-oku';
    return '';
  },

  dedektorAl() {
    if (this.dedektor) return this.dedektor;
    try {
      this.dedektor = new BarcodeDetector({ formats: ['qr_code'] });
    } catch (e) {
      this.dedektor = new BarcodeDetector();
    }
    return this.dedektor;
  },

  async ac() {
    if (document.getElementById('tara-katman')) return;
    // Önceki taramadan kalan durum: yeniden açılışta kamera döngüsü hemen
    // bitmesin (bitti/mesgul sıfırlanır).
    this.bitti = false;
    this.mesgul = false;
    this.cerceve = 0;
    this.hataSayisi = 0;
    this.sonKare = 0;

    const katman = document.createElement('div');
    katman.id = 'tara-katman';
    katman.innerHTML = `
      <style>
        #tara-katman{position:fixed;inset:0;background:#07120e;z-index:9998;display:flex;flex-direction:column;align-items:center;padding:18px 14px;color:#fff;font-family:system-ui,sans-serif}
        #tara-katman video{width:100%;max-width:520px;border-radius:12px;background:#000;flex:0 1 auto}
        #tara-katman .tara-mesaj{margin:16px 0 4px;font-size:17px;text-align:center;min-height:26px}
        #tara-katman .tara-buyuk{width:100%;max-width:520px;min-height:56px;font-size:18px;border:0;border-radius:12px;margin-top:12px;cursor:pointer}
        #tara-katman .tara-vazgec{background:#274238;color:#fff}
        #tara-katman .tara-foto{background:#fff;color:#12352a}
        #tara-katman .tara-sonuc{margin-top:14px;font-size:15px;text-align:center;word-break:break-all;max-width:520px}
      </style>
      <div style="font-size:19px;font-weight:700;margin-bottom:12px">Kamerayla Etiket Tara</div>
      <video id="tara-video" autoplay playsinline muted></video>
      <div class="tara-mesaj" id="tara-mesaj">Etiketi kameraya, çerçeveye sığacak şekilde tutun…</div>
      <label class="tara-buyuk tara-foto" style="display:flex;align-items:center;justify-content:center" for="tara-dosya">
        Fotoğraf Çekerek Tara
      </label>
      <input type="file" id="tara-dosya" accept="image/*" capture="environment" hidden>
      <button type="button" class="tara-buyuk tara-vazgec" id="tara-vazgec">Vazgeç</button>
      <div class="tara-sonuc" id="tara-sonuc"></div>`;
    document.body.appendChild(katman);

    const mesaj = (m) => { const el = document.getElementById('tara-mesaj'); if (el) el.textContent = m; };
    const sonuc = (m) => { const el = document.getElementById('tara-sonuc'); if (el) el.textContent = m; };
    const videoyuGizle = () => {
      const v = document.getElementById('tara-video');
      if (v) v.style.display = 'none';
    };

    document.getElementById('tara-vazgec').addEventListener('click', () => this.kapat());
    document.getElementById('tara-dosya').addEventListener('change', (ev) => this.fotografIsle(ev, mesaj, sonuc));

    const sorun = this.destekKontrol();
    if (sorun === 'guvenliBaglantiYok') {
      videoyuGizle();
      mesaj('Bu sayfa güvenli bağlantı (https) ile açılmalı; kamera yalnız orada çalışır. "Fotoğraf Çekerek Tara"yı yine deneyebilirsiniz.');
      return;
    }
    if (sorun === 'kameraApiYok') {
      videoyuGizle();
      mesaj('Bu tarayıcı kamerayı açamıyor. "Fotoğraf Çekerek Tara" ile deneyin; o da olmazsa telefonunuzun kamera uygulamasıyla ya da Lens ile tarayın.');
      return;
    }
    if (sorun === 'apiYok') {
      videoyuGizle();
      mesaj('Bu tarayıcıda canlı kamera taraması yok. "Fotoğraf Çekerek Tara" ile etiketin fotoğrafını çekin.');
      return;
    }

    let akis;
    try {
      akis = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: { ideal: 'environment' } },
        audio: false
      });
    } catch (e) {
      mesaj('Kameraya izin verilmedi ya da kamera açılamadı. İzin verirseniz etiketi kamerayla tarayabilirsiniz. Dilerseniz "Fotoğraf Çekerek Tara" ile deneyin.');
      return;
    }
    this.akis = akis;
    const video = document.getElementById('tara-video');
    if (!video) { this.durdur(); return; }
    video.srcObject = akis;
    try { await video.play(); } catch (e) { /* oynatma kare döngüsünde denenir */ }
    this.dongu(video, mesaj, sonuc);
  },

  async dongu(video, mesaj, sonuc) {
    // BarcodeDetector gerçekten QR destekliyorsa mevcut yol (Android) aynen.
    if ('BarcodeDetector' in window && await this.barkodQrDestekliyor()) {
      this.donguBarkod(video, mesaj, sonuc);
      return;
    }
    // iOS Safari: BarcodeDetector yok (ya da QR desteklemiyor) → kare yedeği.
    if (this.qrOkuVarMi()) {
      this.donguKare(video, mesaj, sonuc);
      return;
    }
    mesaj('Bu tarayıcı canlı kamera taramasını desteklemiyor. "Fotoğraf Çekerek Tara" ile deneyin.');
    this.durdur();
  },

  /** BarcodeDetector QR biçimini gerçekten destekliyor mu? Bilinmiyorsa true. */
  async barkodQrDestekliyor() {
    try {
      if (typeof BarcodeDetector.getSupportedFormats === 'function') {
        const bicimler = await BarcodeDetector.getSupportedFormats();
        if (Array.isArray(bicimler)) return bicimler.includes('qr_code');
      }
    } catch (e) { /* sorgulanamıyorsa mevcut yol korunur */ }
    return true;
  },

  async donguBarkod(video, mesaj, sonuc) {
    let dedektor;
    try {
      dedektor = this.dedektorAl();
    } catch (e) {
      mesaj('Bu tarayıcı canlı kamera taramasını desteklemiyor. "Fotoğraf Çekerek Tara" ile deneyin.');
      this.durdur();
      return;
    }
    const adim = async () => {
      if (this.bitti) return;
      if (video.readyState >= 2 && !this.mesgul) {
        this.mesgul = true;
        try {
          const bulunanlar = await dedektor.detect(video);
          this.hataSayisi = 0;
          if (bulunanlar && bulunanlar.length && bulunanlar[0].rawValue) {
            this.bitti = true;
            this.bulguyuIsle(bulunanlar[0].rawValue, mesaj, sonuc);
            return;
          }
        } catch (e) {
          // Tek kare hatası normaldir; sürekli hata cihaz desteklemiyor demektir.
          this.hataSayisi = (this.hataSayisi || 0) + 1;
          if (this.hataSayisi > 90) {
            mesaj('Canlı tarama bu cihazda çalışmıyor. "Fotoğraf Çekerek Tara" ile deneyin.');
            this.durdur();
            return;
          }
        }
        this.mesgul = false;
      }
      this.cerceve = requestAnimationFrame(adim);
    };
    this.cerceve = requestAnimationFrame(adim);
  },

  /**
   * BarcodeDetector olmayan tarayıcılarda (iOS Safari) canlı yedek:
   * video karesi küçük tuvale çizilir, QrOku ile çözülür. Kare aralığı
   * sınırlıdır (400 ms); döngü requestAnimationFrame ile ilerler, böylece
   * çözümleme arasında arayüz nefes alır.
   */
  donguKare(video, mesaj, sonuc) {
    const ARALIK_MS = 400; // 300-500 ms aralığı: pil ve arayüz dengesi
    if (!this.sonKare) this.sonKare = 0;
    const adim = async () => {
      if (this.bitti) return;
      const simdi = Date.now();
      if (video.readyState >= 2 && video.videoWidth > 0
          && !this.mesgul && simdi - this.sonKare >= ARALIK_MS) {
        this.mesgul = true;
        this.sonKare = simdi;
        try {
          const veri = this.videoVerisi(video);
          if (veri) {
            this.hataSayisi = 0;
            const raw = QrOku.goruntuVerisiCoz(veri);
            if (raw) {
              this.bitti = true;
              this.bulguyuIsle(raw, mesaj, sonuc);
              return;
            }
          } else {
            this.hataSayisi = (this.hataSayisi || 0) + 1;
          }
        } catch (e) {
          this.hataSayisi = (this.hataSayisi || 0) + 1;
        }
        this.mesgul = false;
        if (this.hataSayisi > 10) {
          mesaj('Kameradan kare alınamadı. "Fotoğraf Çekerek Tara" ile deneyin.');
          this.durdur();
          return;
        }
      }
      this.cerceve = requestAnimationFrame(adim);
    };
    this.cerceve = requestAnimationFrame(adim);
  },

  /** Video karesini küçük tuvale çizip piksel verisi döndürür (uzun kenar ~640 px). */
  videoVerisi(video) {
    const g = video.videoWidth;
    const y = video.videoHeight;
    if (!g || !y) return null;
    const olcek = Math.min(1, 640 / Math.max(g, y));
    const w = Math.max(1, Math.round(g * olcek));
    const h = Math.max(1, Math.round(y * olcek));
    if (!this.kareTuvali) {
      this.kareTuvali = document.createElement('canvas');
      this.kareBaglami = this.kareTuvali.getContext('2d', { willReadFrequently: true });
    }
    const ctx = this.kareBaglami;
    if (!ctx) return null;
    this.kareTuvali.width = w;
    this.kareTuvali.height = h;
    ctx.drawImage(video, 0, 0, w, h);
    return ctx.getImageData(0, 0, w, h);
  },

  /**
   * Seçilen fotoğrafı çözer. Sıra: BarcodeDetector (varsa) → QrOku (saf JS).
   * iOS'ta BarcodeDetector yoktur; QrOku devreye girer.
   */
  async fotografIsle(ev, mesaj, sonuc) {
    const dosya = ev.target.files && ev.target.files[0];
    if (!dosya) return;
    mesaj('Fotoğraf okunuyor…');
    try {
      const gorsel = await this.dosyaGorseli(dosya);
      let bulunan = null;

      if ('BarcodeDetector' in window) {
        try {
          const sonuclar = await this.dedektorAl().detect(gorsel);
          if (sonuclar && sonuclar.length && sonuclar[0].rawValue) bulunan = sonuclar[0].rawValue;
        } catch (e) { /* QrOku yedeğine düş */ }
      }

      if (!bulunan && typeof QrOku !== 'undefined' && QrOku) {
        const veri = this.gorselVerisi(gorsel);
        if (veri) bulunan = QrOku.goruntuVerisiCoz(veri);
      }

      if (bulunan) {
        this.bitti = true;
        this.bulguyuIsle(bulunan, mesaj, sonuc);
      } else if (this.fotoYolu() === '') {
        mesaj('Bu tarayıcı fotoğraftan kod okuyamıyor. Telefon kamerası uygulamasıyla ya da Lens ile tarayın.');
      } else {
        mesaj('Fotoğrafta kod bulunamadı. Etiketi düz ve yakın çekip tekrar deneyin.');
      }
    } catch (e) {
      mesaj('Fotoğraf okunamadı. Tekrar deneyin.');
    }
    ev.target.value = '';
  },

  /** Dosyayı ImageBitmap ya da <img> olarak açar (iOS'ta HEIC için <img> yedeği). */
  async dosyaGorseli(dosya) {
    if (typeof createImageBitmap === 'function') {
      try { return await createImageBitmap(dosya); } catch (e) { /* aşağıdaki yol */ }
    }
    return await new Promise((coz, reddet) => {
      const url = URL.createObjectURL(dosya);
      const img = new Image();
      img.onload = () => { URL.revokeObjectURL(url); coz(img); };
      img.onerror = () => { URL.revokeObjectURL(url); reddet(new Error('görsel açılamadı')); };
      img.src = url;
    });
  },

  /** Görseli tuvale çizip piksel verisi döndürür (çok büyük fotoğraf küçültülür). */
  gorselVerisi(gorsel) {
    const g = gorsel.width || gorsel.naturalWidth;
    const y = gorsel.height || gorsel.naturalHeight;
    if (!g || !y) return null;
    const olcek = Math.min(1, 2000 / Math.max(g, y));
    const w = Math.max(1, Math.round(g * olcek));
    const h = Math.max(1, Math.round(y * olcek));
    const tuval = document.createElement('canvas');
    tuval.width = w;
    tuval.height = h;
    const ctx = tuval.getContext('2d', { willReadFrequently: true });
    if (!ctx) return null;
    ctx.drawImage(gorsel, 0, 0, w, h);
    try {
      return ctx.getImageData(0, 0, w, h);
    } catch (e) {
      return null;
    }
  },

  bulguyuIsle(raw, mesaj, sonuc) {
    this.durdur();
    let id = null;
    try {
      const u = new URL(raw, location.origin);
      const m = u.pathname.match(/^\/etiket\/([^/]+)\/?$/);
      if (u.origin === location.origin && m) id = decodeURIComponent(m[1]);
    } catch (e) { /* adres değilse id boş kalır */ }

    if (id) {
      const tokenVar = typeof Oturum !== 'undefined' && Oturum.token();
      const katman = document.getElementById('tara-katman');
      if (katman) katman.remove();
      if (tokenVar && typeof etiketGoster === 'function') {
        etiketGoster(id);
      } else if (!tokenVar) {
        try { sessionStorage.setItem('bekleyen_etiket_id', id); } catch (e) {}
        if (typeof Uygulama !== 'undefined' && document.getElementById('sayfa')) {
          Uygulama.girisEkrani();
        }
        if (typeof bildir === 'function') {
          bildir('Etiket okundu. Etiketi görmek için giriş yapın.', null);
        }
      } else if (typeof bildir === 'function') {
        bildir('Etiket okundu ama etiket ekranı yüklenemedi.', 'hata');
      }
      return;
    }
    // Bizim etiketimiz değil: yalnız göster, yönlendirme yapma.
    mesaj('Bu kod okundu ama bu bizim etiket kodumuz değil.');
    sonuc(raw);
  },

  durdur() {
    if (this.cerceve) cancelAnimationFrame(this.cerceve);
    this.cerceve = 0;
    if (this.akis) {
      this.akis.getTracks().forEach(t => { try { t.stop(); } catch (e) {} });
      this.akis = null;
    }
  },

  kapat() {
    this.bitti = true;
    this.durdur();
    const katman = document.getElementById('tara-katman');
    if (katman) katman.remove();
  }
};
