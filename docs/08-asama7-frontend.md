# Aşama 7 — Frontend

Tarih: 2026-12-01

## Ne yapıldı

Sıfır bağımlılıkla (React/Vite/Tailwind yok) 11 modülün arayüzü yazıldı.

| Dosya | Satır | İçerik |
|---|---|---|
| `app/public/index.html` | 24 | Kabuk |
| `app/public/css/app.css` | ~700 | Tasarım sistemi (renk, tipografi, kart, tablo, modal, form, duyarlı) |
| `app/public/js/core.js` | ~330 | API istemcisi, oturum, biçimlendirme, Türkçe sıralama, modal, bildirim |
| `app/public/js/views.js` | ~560 | Genel Bakış, Müşteriler, Hayvanlar |
| `app/public/js/views2.js` | ~470 | Hisseler, Ödeme, Kesim, Dağıtım |
| `app/public/js/views3.js` | ~600 | Muhasebe, Bölgeler, Raporlar, Kullanıcılar, Dönem |
| `app/public/js/app.js` | ~380 | Giriş, kabuk, menü, yönlendirme |

**Toplam: ~3.050 satır**, hiçbir kütüphane yok.

## Tasarım dili — ekran görüntülerinden

| Öğe | Değer |
|---|---|
| Ana renk | `#022c22` (koyu yeşil) |
| Vurgu | `#0f6b57` |
| Zemin | `#f4f7f5` |
| Kart | beyaz, 1px kenarlık, 10px köşe, hafif gölge |
| Rozetler | yeşil (tamam), turuncu (bekliyor), kırmızı (risk), mavi (bilgi) |
| Yazı | Segoe UI / sistem |
| Tablo | 11.5px büyük harf başlık, 13.5px gövde, hover |

Soldaki koyu yeşil menü, sağdaki beyaz içerik, üstteki dönem rozeti — hepsi orijinaldeki gibi.

## Ekranlar

| # | Ekran | Ne var |
|---|---|---|
| 1 | **Genel Bakış** | 8 KPI kartı, bölgeye göre satış tablosu, son işlemler |
| 2 | **Müşteriler** | Arama + bölge filtresi, borç sütunları, TC maskeli, izin rozeti; detayda geçmiş yıllar + ödeme listesi; ekle/düzenle |
| 3 | **Hayvanlar** | Tür filtresi, dolu/boş hisse, hisse fiyatı; detayda hisse listesi + "Sat" |
| 4 | **Hisseler** | Aşama filtresi, ödeme rozeti, **Etiket** (QR + yazdırma) |
| 5 | **Ödeme Takibi** | Saat damgalı ödeme listesi |
| 6 | **Kesim Planlama** | Plan kartları, hayvan seçimi, "Tamamla"/"İptal" |
| 7 | **Et Dağıtımı** | Müşteri + aşama, "İlerlet" / "Teslim Et" |
| 8 | **Muhasebe** | Gelir/gider/kâr KPI, kategori dökümü, manuel hareket, "Gider Ekle" (kurban öncesi/sonrası masraf kategori önerisi) |
| 9 | **Bölgeler** | Bölge kartları, sürücü ekle/sil |
| 10 | **Raporlar** | 4 sekme: Borçlular, İşlemler, Ödemeler, Bölge Özeti |
| 11 | **Kullanıcılar** | Rol rozeti, oturum sayısı, kilit aç, şifre sıfırla, devre dışı |
| + | **Dönem Yönetimi** | Yıl listesi, yeni dönem açma uyarısı |

## Öne çıkanlar

### Türkçe sıralama (tarayıcıda da doğru)
`trSirala()` — PHP'deki `Tr::sortKey()` mantığının JS karşılığı. 29 harfli Türk alfabesine göre
sayı anahtarı üretip karşılaştırıyor. `Çarşı` artık `Zeytin`den önce geliyor.

### Etiket + QR
Hisseler ekranındaki "Etiket" düğmesi:
- `/etiket/{id}` verisini çeker (girişli)
- QR'ı `Authorization` başlığıyla `fetch` edip **data URI**'ye çevirir (görsel isteği jeton taşıyamaz)
- 7 aşamalı süreç şeridi, küpe no, alıcı bilgisi gösterir
- **TC ve tutar yok**

### Geçmiş dönem koruması
Aktif olmayan dönem seçilince üstte turuncu uyarı çıkar; düzenleme denemeleri backend'de 403 döner.

### İlk girişte şifre değiştirme
`must_change_password` bayrağı varsa zorunlu şifre ekranı açılır, atlanamaz.

### Oturum yönetimi
401 alınınca oturum temizlenir ve giriş ekranına dönülür. Token `localStorage`'da tutulur
(XSS'e karşı `e()` kaçış fonksiyonu her yerde zorunlu).

## Doğrulama (gerçek tarayıcı)

```
node --check core.js   → OK
node --check views.js  → OK
node --check views2.js → OK
node --check views3.js → OK
node --check app.js    → OK

Masaüstü 1440×900: giriş formu ✅  başlık ✅  logo ✅  yatay taşma YOK  JS hatası 0
Mobil     390×844: giriş formu ✅  başlık ✅  logo ✅  yatay taşma YOK  JS hatası 0
```

Giriş ekranı ekran görüntüsüyle **gözle doğrulandı** — renk, hizalama, tipografi yerinde.

## Dürüst sınırlar

| Konu | Durum |
|---|---|
| **Gerçek backend ile çalıştırma** | **YAPILMADI** — MySQL yok, gerçek giriş yapılamadı |
| İç ekranların render testi | **YAPILMADI** — giriş gerektiriyor |
| **Ekran görüntüsü karşılaştırması** | Yalnız **giriş ekranı** karşılaştırıldı; 11 modülün görsel eşleşmesi **doğrulanmadı** |
| Ödeme ekranı | ✅ Ayrı ödeme ucu eklendi (2026-12-02) — `POST /dagitim/{id}/odeme` |
| Excel/PDF dışa aktarma | **Yok** |
| Çevrimdışı | Yok |
| Erişilebilirlik | `aria-label`, `aria-modal`, odak yönetimi, klavye Escape var; **ekran okuyucu ile test edilmedi** |

### Ayrı ödeme kaydı — ✅ tamamlandı (2026-12-02)
Sonradan tahsilat için `POST /dagitim/{shareId}/odeme` ucu eklendi
(`Animals::odemeEkle()`). Kalan bakiye aşımı reddedilir, 1 kuruş toleransı bakiyeye
kırpılır, saha rolü yalnız kendi bölgesine ödeme girebilir. Frontend `odemeFormu()`
borçlu listesini (`GET /rapor/borclular`) kullanır ve kayıt sonrası listeyi yeniler.

## Projenin durumu

| Aşama | Durum |
|---|---|
| 0-6 backend | ✅ tamam (197 test) |
| 7 frontend | ✅ yazıldı, **kısmi doğrulama** |
| 8 Gerçek DB doğrulaması | ⬜ ProFreeHost'ta yapılacak |

**~3.050 satır frontend + 26 PHP dosyası + 63 rota + 197 test.**
