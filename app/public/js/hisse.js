/* ============================================================
   ÇATI Kurban — Misafir hisse sayfası
   İmzalı bağlantıdaki (?h=&b=&i=) bilgiyi açık API ucundan
   (GET /api/public/hisse) çeker ve gösterir.
   - Geçerli imza: hisse özeti + müşteri iletişim bilgileri
   - Geçersiz/süresi dolmuş imza: yalnız maskeli özet
   Hiçbir kişisel veri sayfaya gömülü değildir; tamamı API'den gelir.
   Bağımlılık yok.
   ============================================================ */
'use strict';

(function () {
  var API_YOLU = 'api/public/hisse';

  function kok() {
    return document.getElementById('kok');
  }

  function e(deger) {
    return String(deger === null || deger === undefined ? '' : deger)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function parametreler() {
    var p = new URLSearchParams(window.location.search);
    return {
      h: (p.get('h') || '').trim(),
      b: (p.get('b') || '').trim(),
      i: (p.get('i') || '').trim()
    };
  }

  function telefonBicim(tel) {
    var d = String(tel || '').replace(/\D+/g, '');
    if (d.length === 10) d = '0' + d;
    if (d.length === 11 && d.charAt(0) === '0') {
      return d.slice(0, 4) + ' ' + d.slice(4, 7) + ' ' + d.slice(7, 9) + ' ' + d.slice(9);
    }
    return String(tel || '');
  }

  function telefonWaSms(tel) {
    var d = String(tel || '').replace(/\D+/g, '');
    if (d.length === 11 && d.charAt(0) === '0') {
      d = '90' + d.slice(1);
    } else if (d.length === 10) {
      d = '90' + d;
    } else if (d.length === 12 && d.indexOf('90') === 0) {
      // zaten uluslararasi TR bicimi
    } else {
      return '';
    }
    return d;
  }

  function kesimSirasiMetni(v) {
    if (v === null || v === undefined || v === '') return '—';
    var n = Number(v);
    if (!isFinite(n)) return '—';
    try {
      return n.toLocaleString('tr-TR', { maximumFractionDigits: 2 });
    } catch (e2) {
      return String(n);
    }
  }

  function kartHtml(baslik, govde, ek) {
    return '<section class="kart">'
      + (baslik ? '<h1>' + e(baslik) + '</h1>' : '')
      + govde
      + (ek || '')
      + '</section>';
  }

  function hataCiz(baslik, mesaj, tekrar) {
    kok().innerHTML = kartHtml(
      '',
      '<p class="hata-baslik">' + e(baslik) + '</p>'
      + '<p class="not">' + e(mesaj) + '</p>'
      + (tekrar ? '<button type="button" class="dugme" data-tekrar>Tekrar dene</button>' : '')
    );
  }

  function satir(etiket, deger) {
    return '<div class="satir"><dt>' + e(etiket) + '</dt><dd>' + deger + '</dd></div>';
  }

  function tamKart(h) {
    var teslim = String(h.teslim_durumu || '');
    var teslimRozet = teslim === 'Teslim edildi'
      ? '<span class="rozet">Teslim edildi</span>'
      : '<span class="rozet turuncu">' + e(teslim || 'Bekliyor') + '</span>';

    var adres = h.adres
      ? '<a href="https://www.google.com/maps/search/?api=1&amp;query='
        + encodeURIComponent(String(h.adres)) + '" target="_blank" rel="noopener">'
        + e(h.adres) + ' <span aria-hidden="true">📍</span></a>'
      : '<span class="soluk">Adres yok</span>';

    var telGoster = h.telefon ? e(telefonBicim(h.telefon)) : '<span class="soluk">Telefon yok</span>';
    var telNorm = telefonWaSms(h.telefon);
    var telHareket = '';
    if (h.telefon && telNorm) {
      telHareket = '<div class="tel-hareket">'
        + '<a class="dugme kucuk" href="https://wa.me/' + e(telNorm) + '" target="_blank" rel="noopener">WhatsApp</a>'
        + '<a class="dugme kucuk ikincil" href="sms:+' + e(telNorm) + '">SMS</a>'
        + '</div>';
    }

    var govde = '<div class="hisse-ust">'
      + '<span><span class="buyuk">' + e(h.hisse_no) + '</span>'
      + ' <span class="etiket">Hisse No</span></span>'
      + teslimRozet
      + '</div>'
      + '<dl>'
      + satir('Kesim Sırası', e(kesimSirasiMetni(h.kesim_sirasi)))
      + satir('Aşama', e(h.asama_etiket || h.asama || '—'))
      + satir('Teslim Durumu', e(teslim || 'Bekliyor'))
      + satir('Müşteri', e(h.musteri || '—'))
      + satir('Telefon', telGoster + telHareket)
      + satir('Adres', adres)
      + '</dl>';

    return kartHtml('Hisse Bilgisi', govde);
  }

  function maskeliKart(h) {
    var govde = '<p class="not">Bu bağlantı geçersiz ya da süresi dolmuş. Kişisel bilgiler gizlilik için maskelendi.</p>'
      + '<dl>'
      + satir('Müşteri', '<span class="ozet-ad">' + e(h.musteri || '—') + '</span>')
      + satir('Telefon', '<span class="ozet-tel">' + e(h.telefon || '—') + '</span>')
      + satir('Adres', '<span class="soluk">Gizli</span>')
      + '</dl>'
      + '<a class="dugme" href="./">Tam bilgi için uygulamaya giriş yapın</a>';

    return kartHtml('Hisse Özeti', govde);
  }

  function yukleniyorCiz() {
    kok().innerHTML = '<div class="kart yukleniyor" role="status">Yükleniyor…</div>';
  }

  async function yukle() {
    var q = parametreler();
    if (!q.h || !q.b || !q.i) {
      hataCiz(
        'Bağlantı eksik',
        'QR kodunu telefonunuzun kamerasıyla tekrar okutun. Sorun sürerse kurumunuzla iletişime geçin.',
        false
      );
      return;
    }

    yukleniyorCiz();

    var yanit;
    try {
      yanit = await fetch(
        API_YOLU + '?h=' + encodeURIComponent(q.h)
          + '&b=' + encodeURIComponent(q.b)
          + '&i=' + encodeURIComponent(q.i),
        { headers: { 'Accept': 'application/json' }, cache: 'no-store' }
      );
    } catch (e2) {
      hataCiz(
        'İnternet bağlantısı kurulamadı',
        'Bağlantınızı kontrol edip tekrar deneyin.',
        true
      );
      return;
    }

    var veri = null;
    try {
      veri = await yanit.json();
    } catch (e2) {
      veri = null;
    }

    if (yanit.status === 429) {
      hataCiz('Çok fazla istek', 'Bir dakika bekleyip tekrar deneyin.', true);
      return;
    }
    if (yanit.status === 404) {
      hataCiz('Hisse bulunamadı', 'QR kodu geçerli bir hisseye ait değil. Etiketi tekrar okutun.', false);
      return;
    }
    if (!yanit.ok || !veri || !veri.hisse) {
      hataCiz(
        'Bilgiler alınamadı',
        (veri && veri.error) ? String(veri.error) : 'Lütfen birkaç saniye sonra tekrar deneyin.',
        true
      );
      return;
    }

    var h = veri.hisse;
    kok().innerHTML = h.maskeli ? maskeliKart(h) : tamKart(h);
  }

  document.addEventListener('click', function (ev) {
    if (ev.target && ev.target.closest && ev.target.closest('[data-tekrar]')) {
      yukle();
    }
  });

  yukle();
})();
