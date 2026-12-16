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
    if (!('BarcodeDetector' in window)) return 'apiYok';
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return 'kameraApiYok';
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
    this.bitti = false;
    this.mesgul = false;
    if (this.cerceve) cancelAnimationFrame(this.cerceve);
    this.cerceve = 0;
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

    document.getElementById('tara-vazgec').addEventListener('click', () => this.kapat());
    document.getElementById('tara-dosya').addEventListener('change', (ev) => this.fotografIsle(ev, mesaj, sonuc));

    const sorun = this.destekKontrol();
    if (sorun === 'guvenliBaglantiYok') {
      mesaj('Bu sayfa güvenli bağlantı ile açılmalı. Kamera yalnızca güvenli bağlantıda çalışır.');
      return;
    }
    if (sorun === 'apiYok' || sorun === 'kameraApiYok') {
      mesaj('Bu tarayıcı kamerayla canlı taramayı desteklemiyor. "Fotoğraf Çekerek Tara" ile deneyin; o da olmazsa telefonunuzun kamera uygulamasıyla ya da Lens ile tarayın.');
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
    const dedektor = this.dedektorAl();
    const adim = async () => {
      if (this.bitti) return;
      if (video.readyState >= 2 && !this.mesgul) {
        this.mesgul = true;
        try {
          const bulunanlar = await dedektor.detect(video);
          if (bulunanlar && bulunanlar.length && bulunanlar[0].rawValue) {
            this.bitti = true;
            this.bulguyuIsle(bulunanlar[0].rawValue, mesaj, sonuc);
            return;
          }
        } catch (e) { /* kare henüz hazır değil, devam */ }
        this.mesgul = false;
      }
      this.cerceve = requestAnimationFrame(adim);
    };
    this.cerceve = requestAnimationFrame(adim);
  },

  async fotografIsle(ev, mesaj, sonuc) {
    const dosya = ev.target.files && ev.target.files[0];
    if (!dosya) return;
    if (!('BarcodeDetector' in window)) {
      mesaj('Bu tarayıcı fotoğraftan kod okuyamıyor. Telefon kamerası uygulamasıyla ya da Lens ile tarayın.');
      return;
    }
    mesaj('Fotoğraf okunuyor…');
    try {
      const bitmap = await createImageBitmap(dosya);
      const bulunanlar = await this.dedektorAl().detect(bitmap);
      bitmap.close();
      if (bulunanlar && bulunanlar.length && bulunanlar[0].rawValue) {
        this.bitti = true;
        this.bulguyuIsle(bulunanlar[0].rawValue, mesaj, sonuc);
      } else {
        mesaj('Fotoğrafta kod bulunamadı. Etiketi düz ve yakın çekip tekrar deneyin.');
      }
    } catch (e) {
      mesaj('Fotoğraf okunamadı. Tekrar deneyin.');
    }
    ev.target.value = '';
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
      } else {
        try { sessionStorage.setItem('bekleyen_etiket_id', id); } catch (e) {}
        if (typeof Uygulama !== 'undefined' && document.getElementById('sayfa')) {
          Uygulama.girisEkrani();
        }
        if (typeof bildir === 'function') {
          bildir('Etiket okundu. Etiketi görmek için giriş yapın.', null);
        }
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
