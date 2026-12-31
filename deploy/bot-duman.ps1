# yeni-kurban canli bot duman testi (ASCII-only, PS 5.1 uyumlu)
# Kimlik gizli/PROFREHOST.md'den okunur, ekrana veya dosyaya yazilmaz.
param([string]$Temel = "https://ckurban.liveblog365.com")

$ErrorActionPreference = "Stop"
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$dog = "C:\Users\user\isler\yeni-kurban\deploy\site-dogrula.ps1"
$gecici = "C:\Users\user\AppData\Local\Temp\opencode\ck-bot"
New-Item -ItemType Directory -Force -Path $gecici | Out-Null

$script:gecti = 0
$script:kaldi = 0
$script:notlar = @()

function Cagri {
    param([string]$Yol, [string]$Yontem = "GET", [string]$Json = "", [string]$Jeton = "")
    $arg = @("-ExecutionPolicy", "Bypass", "-File", $dog, "-Yol", $Yol, "-Yontem", $Yontem, "-Temel", $Temel)
    if ($Jeton -ne "") { $arg += @("-Jeton", $Jeton) }
    $dosya = ""
    if ($Json -ne "") {
        $dosya = Join-Path $gecici (([guid]::NewGuid().ToString()) + ".json")
        [System.IO.File]::WriteAllText($dosya, $Json, (New-Object System.Text.UTF8Encoding($false)))
        $arg += @("-GovdeDosya", $dosya)
    }
    $cikti = & powershell @arg 2>&1 | ForEach-Object { "$_" }
    if ($dosya -ne "") { Remove-Item $dosya -Force -ErrorAction SilentlyContinue }
    $kod = 0
    $govde = ""
    $basladi = $false
    foreach ($satir in $cikti) {
        if ($satir -match '^HTTP (\d+)$') { $kod = [int]$Matches[1]; $basladi = $true; continue }
        if ($basladi) { $govde += $satir }
    }
    $veri = $null
    if ($govde -ne "") { try { $veri = $govde | ConvertFrom-Json } catch { $veri = $null } }
    return [pscustomobject]@{ Kod = $kod; Veri = $veri; Ham = $govde }
}

function Bekle {
    param([string]$Ad, [int]$Beklenen, $Yanit)
    if ($Yanit.Kod -eq $Beklenen) {
        $script:gecti++
        Write-Host ("  OK   {0} (HTTP {1})" -f $Ad, $Yanit.Kod) -ForegroundColor Green
    } else {
        $script:kaldi++
        $mesaj = $Yanit.Ham
        if ($mesaj.Length -gt 300) { $mesaj = $mesaj.Substring(0,300) }
        Write-Host ("  FAIL {0} - beklenen {1}, gelen {2}: {3}" -f $Ad, $Beklenen, $Yanit.Kod, $mesaj) -ForegroundColor Red
    }
}

function Kontrol {
    param([string]$Ad, [bool]$Dogru, [string]$Ek = "")
    if ($Dogru) {
        $script:gecti++
        Write-Host ("  OK   {0} {1}" -f $Ad, $Ek) -ForegroundColor Green
    } else {
        $script:kaldi++
        Write-Host ("  FAIL {0} {1}" -f $Ad, $Ek) -ForegroundColor Red
    }
}

function IkiliIstek {
    param([string]$Yol, [string]$Jeton)
    $r0 = Invoke-WebRequest -Uri ($Temel + "/") -TimeoutSec 40 -UseBasicParsing
    $m = [regex]::Matches($r0.Content, 'toNumbers\("([0-9a-f]+)"\)')
    if ($m.Count -lt 3) { return [pscustomobject]@{ Kod = 0; Tur = ""; Bayt = 0 } }
    $aes = [System.Security.Cryptography.Aes]::Create()
    $aes.Mode = [System.Security.Cryptography.CipherMode]::CBC
    $aes.Padding = [System.Security.Cryptography.PaddingMode]::None
    $aes.Key = [byte[]]($m[0].Groups[1].Value -split '(..)' | Where-Object { $_ } | ForEach-Object { [Convert]::ToByte($_, 16) })
    $aes.IV  = [byte[]]($m[1].Groups[1].Value -split '(..)' | Where-Object { $_ } | ForEach-Object { [Convert]::ToByte($_, 16) })
    $bayt = [byte[]]($m[2].Groups[1].Value -split '(..)' | Where-Object { $_ } | ForEach-Object { [Convert]::ToByte($_, 16) })
    $coz = -join ($aes.CreateDecryptor().TransformFinalBlock($bayt, 0, $bayt.Length) | ForEach-Object { $_.ToString("x2") })
    $ot = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $ot.Cookies.Add((New-Object System.Net.Cookie("__test", $coz, "/", ([Uri]$Temel).Host)))
    $p = @{ Uri = ($Temel + $Yol + "?i=1"); TimeoutSec = 60; UseBasicParsing = $true; Method = "GET"; WebSession = $ot }
    if ($Jeton -ne "") { $p.Headers = @{ Authorization = "Bearer $Jeton" } }
    try {
        $r = Invoke-WebRequest @p
        return [pscustomobject]@{ Kod = [int]$r.StatusCode; Tur = $r.Headers["Content-Type"]; Bayt = $r.RawContentLength }
    } catch {
        $yk = $_.Exception.Response
        if ($yk -ne $null) { return [pscustomobject]@{ Kod = [int]$yk.StatusCode; Tur = ""; Bayt = 0 } }
        return [pscustomobject]@{ Kod = 0; Tur = ""; Bayt = 0 }
    }
}

# ---------------- 0) Bot hesabiyla giris ----------------
Write-Host "`n=== 0) Bot girisi ===" -ForegroundColor Cyan
$satirlar = Get-Content "C:\Users\user\isler\gizli\PROFREHOST.md" -Encoding UTF8
$epostaSat = $satirlar | Where-Object { $_ -match '^E-posta\s*:' } | Select-Object -First 1
$sifreEt = ([char]0x015E).ToString() + 'ifre'
$sifreSat = $satirlar | Where-Object { $_ -match ('^' + $sifreEt + '\s*:') } | Select-Object -First 1
if (-not $epostaSat -or -not $sifreSat) { Write-Host "Kimlik satirlari bulunamadi." -ForegroundColor Red; exit 1 }
$eposta = ($epostaSat -replace '^E-posta\s*:\s*', '').Trim()
$sifre  = ($sifreSat  -replace ('^' + $sifreEt + '\s*:\s*'), '').Trim()
$loginJson = @{ email = $eposta; password = $sifre } | ConvertTo-Json -Compress
$r = Cagri -Yol "/api/giris" -Yontem "POST" -Json $loginJson
$loginJson = ""
Bekle "bot admin girisi" 200 $r
$Jeton = if ($r.Veri) { [string]$r.Veri.token } else { "" }
Kontrol "jeton alindi" ($Jeton.Length -gt 20)
if ($Jeton -eq "") { Write-Host "Jeton yok, test durduruldu." -ForegroundColor Red; exit 1 }

$ek = "BOT" + (Get-Date -Format "yyyyMMddHHmmss") + (Get-Random -Minimum 100 -Maximum 999)
$png = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
$resimJson = "data:image/png;base64,$png"

# ---------------- 1) Mevcut durum (okuma) ----------------
Write-Host "`n=== 1) Canli okuma uc lari ===" -ForegroundColor Cyan
$rSaglik = Cagri -Yol "/api/saglik"
Bekle "saglik" 200 $rSaglik
Kontrol "db ok" ($rSaglik.Veri.db -eq "ok")

$ucList = @(
  @("/api/bolgeler","bolgeler"), @("/api/musteriler","musteriler"),
  @("/api/hayvanlar","hayvanlar"),
  @("/api/rapor/ozet","rapor ozet"), @("/api/rapor/bilgi-eksikler","bilgisi eksikler"),
  @("/api/rapor/odeme-hareketleri","odeme hareketleri"), @("/api/dagitim","dagitim"),
  @("/api/kullanicilar","kullanicilar"), @("/api/rapor/bolgeler","bolge ozeti")
)
foreach ($u in $ucList) {
  $rr = Cagri -Yol $u[0] -Jeton $Jeton
  Bekle $u[1] 200 $rr
}

# Mevcut bir odemenin makbuzu
$od = Cagri -Yol "/api/rapor/odeme-hareketleri?boy=1" -Jeton $Jeton
$ilkOdemeId = if ($od.Veri -and @($od.Veri.items).Count -gt 0) { [string]$od.Veri.items[0].id } else { "" }
if ($ilkOdemeId -ne "") {
  $mk = Cagri -Yol ("/api/odemeler/" + $ilkOdemeId + "/makbuz") -Jeton $Jeton
  Bekle "mevcut odeme makbuzu" 200 $mk
  Kontrol "makbuzda iletisim + hayvan + receipt_no anahtarlari" ($null -ne $mk.Veri.makbuz.iletisim -and $null -ne $mk.Veri.makbuz.hayvan -and $null -ne $mk.Veri.makbuz.odeme.receipt_no) ("anahtarlar=" + (($mk.Veri.makbuz.PSObject.Properties.Name) -join ','))
  $mk2 = Cagri -Yol ("/api/rapor/odeme-makbuz/" + $ilkOdemeId) -Jeton $Jeton
  Bekle "rapor odeme-makbuz" 200 $mk2
} else {
  Write-Host "  (mevcut odeme yok, makbuz okuma atlandi)" -ForegroundColor DarkGray
}

# ---------------- 2) Bolge ----------------
Write-Host "`n=== 2) Bot bolgesi ===" -ForegroundColor Cyan
$r = Cagri -Yol "/api/bolgeler" -Yontem "POST" -Json ('{"name":"' + $ek + '"}') -Jeton $Jeton
Bekle "bolge ekle" 200 $r
$bolgeId = if ($r.Veri) { [string]$r.Veri.region.id } else { "" }
$r2 = Cagri -Yol "/api/bolgeler" -Yontem "POST" -Json ('{"name":"' + $ek + '"}') -Jeton $Jeton
Bekle "ayni bolge tekrar -> 422" 422 $r2
if ($bolgeId -eq "") { Write-Host "Bolge ID yok, test durduruldu." -ForegroundColor Red; exit 1 }

# ---------------- 3) Musteriler (dolu + eksik) ----------------
Write-Host "`n=== 3) Bot musterileri ===" -ForegroundColor Cyan
$musTam = @{ name = ($ek + " TAM"); phone = "05001112233"; phone2 = "05004445566"; address = "Bot Mahallesi 1 No"; ref_name = "Bot Referans"; vekalet = $true; region_id = $bolgeId } | ConvertTo-Json -Compress
$r = Cagri -Yol "/api/musteriler" -Yontem "POST" -Json $musTam -Jeton $Jeton
Bekle "dolu musteri ekle" 200 $r
$musTamId = if ($r.Veri) { [string]$r.Veri.customer.id } else { "" }
$musEksik = @{ name = ($ek + " EKSIK"); region_id = $bolgeId } | ConvertTo-Json -Compress
$r = Cagri -Yol "/api/musteriler" -Yontem "POST" -Json $musEksik -Jeton $Jeton
Bekle "eksik musteri ekle" 200 $r
$musEksikId = if ($r.Veri) { [string]$r.Veri.customer.id } else { "" }
$det = Cagri -Yol ("/api/musteriler/" + $musTamId) -Jeton $Jeton
Bekle "dolu musteri detay" 200 $det
Kontrol "phone2/adres/vekalet/ref_name kayitli" ($det.Veri.customer.phone2 -eq "05004445566" -and $det.Veri.customer.vekalet -eq $true -and $det.Veri.customer.ref_name -eq "Bot Referans")
$eksikRapor = Cagri -Yol "/api/rapor/bilgi-eksikler?boy=500" -Jeton $Jeton
Bekle "bilgi-eksikler raporu" 200 $eksikRapor
$bulunan = @($eksikRapor.Veri.items) | Where-Object { $_.id -eq $musEksikId } | Select-Object -First 1
Kontrol "eksik musteri raporda + telefon/adres/ucret/vekalet eksik" ($null -ne $bulunan -and $bulunan.telefon_yok -eq 1 -and $bulunan.adres_yok -eq 1 -and $bulunan.vekalet_yok -eq 1 -and $bulunan.ucret_yok -eq 1) ("eksikler=" + $bulunan.eksikler)

# ---------------- 4) Hayvanlar (BBAS + KBAS, tur_detay + resim) ----------------
Write-Host "`n=== 4) Bot hayvanlari (BBAS / KBAS) ===" -ForegroundColor Cyan
$bbas = @{
  type = "BBAS"; tag_no = ($ek + "-B"); breed = "Yerli"; sale_price = 210000; buy_price = 150000;
  share_count = 7; tur_detay = "Dana"; kesim_sirasi = 1; hayvan_resim = $resimJson
} | ConvertTo-Json -Compress
$r = Cagri -Yol "/api/hayvanlar" -Yontem "POST" -Json $bbas -Jeton $Jeton
Bekle "BBAS hayvan ekle (Dana + resim)" 200 $r
$bbasId = if ($r.Veri) { [string]$r.Veri.animal.id } else { "" }
$kbas = @{
  type = "KBAS"; tag_no = ($ek + "-K"); breed = "Kecili"; sale_price = 30000; buy_price = 20000;
  share_count = 1; tur_detay = ("Di" + [char]0x015F + "i"); kesim_sirasi = 2; hayvan_resim = $resimJson
} | ConvertTo-Json -Compress
$r = Cagri -Yol "/api/hayvanlar" -Yontem "POST" -Json $kbas -Jeton $Jeton
Bekle "KBAS hayvan ekle (Disi + resim)" 200 $r
$kbasId = if ($r.Veri) { [string]$r.Veri.animal.id } else { "" }
$kbHatali = '{"type":"KBAS","tag_no":"' + $ek + '-K2","sale_price":30000,"buy_price":20000,"share_count":2}'
$r = Cagri -Yol "/api/hayvanlar" -Yontem "POST" -Json $kbHatali -Jeton $Jeton
Bekle "KBAS hisse sayisi 2 -> 422" 422 $r
$bbasHatali = '{"type":"BBAS","tag_no":"' + $ek + '-B2","sale_price":180000,"buy_price":150000,"share_count":6}'
$r = Cagri -Yol "/api/hayvanlar" -Yontem "POST" -Json $bbasHatali -Jeton $Jeton
Bekle "BBAS hisse sayisi 6 -> 422" 422 $r

$liste = Cagri -Yol "/api/hayvanlar?boy=200" -Jeton $Jeton
Bekle "hayvan listesi" 200 $liste
$lb = @($liste.Veri.items) | Where-Object { $_.id -eq $bbasId } | Select-Object -First 1
$lk = @($liste.Veri.items) | Where-Object { $_.id -eq $kbasId } | Select-Object -First 1
Kontrol "listede ham hayvan_resim yok, resim_var true" ($null -ne $lb -and -not $lb.PSObject.Properties["hayvan_resim"] -and $lb.resim_var -eq $true)
Kontrol "listede tur_detay dogru (Dana / Disi)" ($lb.tur_detay -eq "Dana" -and $lk.tur_detay -eq ("Di" + [char]0x015F + "i")) ("BBAS=" + $lb.tur_detay + " KBAS=" + $lk.tur_detay)
$db = Cagri -Yol ("/api/hayvanlar/" + $bbasId) -Jeton $Jeton
Bekle "BBAS detay" 200 $db
Kontrol "detayda tur_detay + resim_var, ham BLOB yok" ($db.Veri.animal.tur_detay -eq "Dana" -and $db.Veri.animal.resim_var -eq $true -and -not $db.Veri.animal.PSObject.Properties["hayvan_resim"])
$imgNo = IkiliIstek -Yol ("/api/hayvanlar/" + $bbasId + "/resim") -Jeton ""
Kontrol "resim ucu jetonsuz -> 401" ($imgNo.Kod -eq 401) ("gelen=" + $imgNo.Kod)
$img = IkiliIstek -Yol ("/api/hayvanlar/" + $bbasId + "/resim") -Jeton $Jeton
Kontrol "resim ucu yetkili -> 200 PNG" ($img.Kod -eq 200 -and $img.Bayt -gt 50 -and $img.Tur -match "image/png") ("kod=" + $img.Kod + " tur=" + $img.Tur + " bayt=" + $img.Bayt)

# ---------------- 5) Hisse satis + odemeler + makbuz ----------------
Write-Host "`n=== 5) Hisse satis, odeme ve makbuz ===" -ForegroundColor Cyan
$sat1 = @{ share_no = 1; customer_id = $musTamId; price = 30000; paid_amount = 0 } | ConvertTo-Json -Compress
$r = Cagri -Yol ("/api/hayvanlar/" + $bbasId + "/hisse-sat") -Yontem "POST" -Json $sat1 -Jeton $Jeton
Bekle "BBAS hisse satisi" 200 $r
$hisseB = @($r.Veri.animal.hisseler) | Where-Object { $_.share_no -eq 1 } | Select-Object -First 1
$hisseBId = if ($hisseB) { [string]$hisseB.id } else { "" }
$sat2 = @{ share_no = 1; customer_id = $musEksikId; price = 30000; paid_amount = 0 } | ConvertTo-Json -Compress
$r = Cagri -Yol ("/api/hayvanlar/" + $kbasId + "/hisse-sat") -Yontem "POST" -Json $sat2 -Jeton $Jeton
Bekle "KBAS hisse satisi" 200 $r
$hisseK = @($r.Veri.animal.hisseler) | Where-Object { $_.share_no -eq 1 } | Select-Object -First 1
$hisseKId = if ($hisseK) { [string]$hisseK.id } else { "" }

$od1 = Cagri -Yol ("/api/dagitim/" + $hisseBId + "/odeme") -Yontem "POST" -Json '{"amount":10000,"method":"Nakit","description":"bot kismi"}' -Jeton $Jeton
Bekle "BBAS kismi odeme 10.000" 200 $od1
Kontrol "hisse durumu Kismi" ($od1.Veri.share.payment_status -eq "Kismi")
$od2 = Cagri -Yol ("/api/dagitim/" + $hisseBId + "/odeme") -Yontem "POST" -Json '{"amount":20000,"method":"Havale"}' -Jeton $Jeton
Bekle "BBAS tamamlama 20.000" 200 $od2
Kontrol "hisse durumu Odendi" ($od2.Veri.share.payment_status -eq "Odendi")
$od3 = Cagri -Yol ("/api/dagitim/" + $hisseKId + "/odeme") -Yontem "POST" -Json '{"amount":5000,"method":"Nakit"}' -Jeton $Jeton
Bekle "KBAS odeme 5.000" 200 $od3
$od4 = Cagri -Yol ("/api/dagitim/" + $hisseBId + "/odeme") -Yontem "POST" -Json '{"amount":1,"method":"Nakit"}' -Jeton $Jeton
Bekle "tam odenmis hisseye odeme -> 409" 409 $od4

# Makbuz 1: BBAS dolu musteri
$mkB = Cagri -Yol ("/api/odemeler/" + $od1.Veri.payment_id + "/makbuz") -Jeton $Jeton
Bekle "BBAS makbuzu" 200 $mkB
Kontrol "otomatik makbuz no dolu" ($null -ne $mkB.Veri.makbuz.odeme.receipt_no -and [string]$mkB.Veri.makbuz.odeme.receipt_no -match '^[0-9]+$') ("no=" + $mkB.Veri.makbuz.odeme.receipt_no)
Kontrol "iletisim alanlari (Tel1/Tel2/Adres/Vekalet/Referans)" ($mkB.Veri.makbuz.iletisim.phone2 -eq "05004445566" -and $mkB.Veri.makbuz.iletisim.vekalet -eq $true -and $mkB.Veri.makbuz.iletisim.referans -eq "Bot Referans" -and $mkB.Veri.makbuz.iletisim.adres -eq "Bot Mahallesi 1 No")
Kontrol "hayvan alanlari (BBas turu=Dana, Kesim Sira, Hisse No)" ($mkB.Veri.makbuz.hayvan.bbas_turu -eq "Dana" -and [double]$mkB.Veri.makbuz.hayvan.kesim_sirasi -eq 1.0 -and [int]$mkB.Veri.makbuz.hayvan.share_no -eq 1) ("bbas=" + $mkB.Veri.makbuz.hayvan.bbas_turu + " kesim=" + $mkB.Veri.makbuz.hayvan.kesim_sirasi + " hisse=" + $mkB.Veri.makbuz.hayvan.share_no)
$mkB2 = Cagri -Yol ("/api/odemeler/" + $od2.Veri.payment_id + "/makbuz") -Jeton $Jeton
Bekle "BBAS 2. makbuz" 200 $mkB2
Kontrol "makbuz nolari sirali ve farkli" (([int]$mkB2.Veri.makbuz.odeme.receipt_no - [int]$mkB.Veri.makbuz.odeme.receipt_no) -eq 1) ("1=" + $mkB.Veri.makbuz.odeme.receipt_no + " 2=" + $mkB2.Veri.makbuz.odeme.receipt_no)
# Makbuz 2: KBAS eksik musteri
$mkK = Cagri -Yol ("/api/odemeler/" + $od3.Veri.payment_id + "/makbuz") -Jeton $Jeton
Bekle "KBAS makbuzu" 200 $mkK
Kontrol "KBas turu = Disi, vekalet = Hayir" ($mkK.Veri.makbuz.hayvan.kbas_turu -eq ("Di" + [char]0x015F + "i") -and $mkK.Veri.makbuz.iletisim.vekalet -eq $false) ("kbas=" + $mkK.Veri.makbuz.hayvan.kbas_turu)

# ---------------- 6) Yetki (jetonsuz) ----------------
Write-Host "`n=== 6) Guvenlik ===" -ForegroundColor Cyan
$j = $Jeton; $Jeton = ""
$r = Cagri -Yol "/api/musteriler"
Bekle "jetonsuz /api/musteriler -> 401" 401 $r
$r = Cagri -Yol ("/api/hayvanlar/" + $bbasId + "/resim")
Bekle "jetonsuz resim -> 401" 401 $r
$Jeton = $j

# ---------------- 7) Temizlik ----------------
Write-Host "`n=== 7) Bot test verisi temizligi ===" -ForegroundColor Cyan
if ($hisseBId -ne "") { $r = Cagri -Yol ("/api/hayvanlar/" + $bbasId + "/hisse/1") -Yontem "DELETE" -Jeton $Jeton; Bekle "BBAS hisse iptal" 200 $r }
if ($hisseKId -ne "") { $r = Cagri -Yol ("/api/hayvanlar/" + $kbasId + "/hisse/1") -Yontem "DELETE" -Jeton $Jeton; Bekle "KBAS hisse iptal" 200 $r }
if ($bbasId -ne "") { $r = Cagri -Yol ("/api/hayvanlar/" + $bbasId) -Yontem "DELETE" -Jeton $Jeton; Bekle "BBAS hayvan sil" 200 $r }
if ($kbasId -ne "") { $r = Cagri -Yol ("/api/hayvanlar/" + $kbasId) -Yontem "DELETE" -Jeton $Jeton; Bekle "KBAS hayvan sil" 200 $r }
if ($musTamId -ne "") { $r = Cagri -Yol ("/api/musteriler/" + $musTamId) -Yontem "DELETE" -Jeton $Jeton; Bekle "dolu musteri sil" 200 $r }
if ($musEksikId -ne "") { $r = Cagri -Yol ("/api/musteriler/" + $musEksikId) -Yontem "DELETE" -Jeton $Jeton; Bekle "eksik musteri sil" 200 $r }
if ($bolgeId -ne "") { $r = Cagri -Yol ("/api/bolgeler/" + $bolgeId) -Yontem "DELETE" -Jeton $Jeton; Bekle "bot bolgesi sil" 200 $r }

Write-Host "`n=== OZET ===" -ForegroundColor Cyan
Write-Host ("GECTI: " + $script:gecti + "   KALDI: " + $script:kaldi)
Write-Host ("BOT ETIKETI: " + $ek)
if ($script:kaldi -gt 0) { exit 1 }
