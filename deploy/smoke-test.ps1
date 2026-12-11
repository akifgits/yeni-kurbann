# yeni-kurban - canli duman testi (A10) + D1 odeme ucu dogrulamasi
# NOT: Bu dosya ASCII-only tutulur; PowerShell 5.1 BOM'suz dosyayi ANSI sanip
# Turkce karakterleri bozuyor. Turkce metinleri buraya yazmayin.
# Kullanim: powershell -ExecutionPolicy Bypass -File deploy\smoke-test.ps1 -Jeton <token>
param(
    [Parameter(Mandatory = $true)][string]$Jeton,
    [string]$Temel = "https://ckurban.liveblog365.com"
)

$ErrorActionPreference = "Stop"
$betik = Join-Path $PSScriptRoot "site-dogrula.ps1"
$gecici = Join-Path $env:TEMP "ck-smoke"
New-Item -ItemType Directory -Force -Path $gecici | Out-Null

$script:gecti = 0
$script:kaldi = 0

function Cagri {
    param(
        [string]$Yol,
        [string]$Yontem = "GET",
        [string]$GovdeJson = ""
    )
    $arg = @("-ExecutionPolicy", "Bypass", "-File", $betik, "-Yol", $Yol, "-Yontem", $Yontem, "-Temel", $Temel)
    if ($Jeton -ne "") { $arg += @("-Jeton", $Jeton) }
    if ($GovdeJson -ne "") {
        $dosya = Join-Path $gecici ((Get-Random).ToString() + ".json")
        [System.IO.File]::WriteAllText($dosya, $GovdeJson, (New-Object System.Text.UTF8Encoding($false)))
        $arg += @("-GovdeDosya", $dosya)
    }
    $cikti = & powershell @arg 2>&1 | ForEach-Object { "$_" }
    $kod = 0
    $govde = ""
    $jsonBasladi = $false
    foreach ($satir in $cikti) {
        if ($satir -match '^HTTP (\d+)$') { $kod = [int]$Matches[1]; $jsonBasladi = $true; continue }
        if ($jsonBasladi) { $govde += $satir }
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
        Write-Host ("  FAIL {0} - beklenen {1}, gelen {2}: {3}" -f $Ad, $Beklenen, $Yanit.Kod, $Yanit.Ham) -ForegroundColor Red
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

Write-Host "`n=== 1) Bolge ===" -ForegroundColor Cyan
$r = Cagri -Yol "/api/bolgeler" -Yontem "POST" -GovdeJson '{"name":"GOKMEYDAN"}'
Bekle "bolge ekle" 200 $r
$bolgeId = $r.Veri.region.id

$r2 = Cagri -Yol "/api/bolgeler" -Yontem "POST" -GovdeJson '{"name":"GOKMEYDAN"}'
Bekle "ayni bolge tekrar -> 422" 422 $r2

Write-Host "`n=== 2) Musteri ===" -ForegroundColor Cyan
$r = Cagri -Yol "/api/musteriler" -Yontem "POST" -GovdeJson ('{"name":"TEST MUSTERI","phone":"05001112233","region_id":"' + $bolgeId + '"}')
Bekle "musteri ekle" 200 $r
$musteriId = $r.Veri.customer.id

Write-Host "`n=== 3) Hayvan ===" -ForegroundColor Cyan
$r = Cagri -Yol "/api/hayvanlar" -Yontem "POST" -GovdeJson '{"type":"BBAS","tag_no":"TR-01-2027","sale_price":210000,"buy_price":150000,"share_count":7}'
Bekle "hayvan ekle" 200 $r
$hayvanId = $r.Veri.animal.id
Kontrol "hisse fiyati = 30.000 (210000/7)" ([double]$r.Veri.animal.share_price -eq 30000) ("gelen=" + $r.Veri.animal.share_price)

Write-Host "`n=== 4) Hisse satisi (0 odeme) ===" -ForegroundColor Cyan
$r = Cagri -Yol ("/api/hayvanlar/" + $hayvanId + "/hisse-sat") -Yontem "POST" -GovdeJson ('{"share_no":1,"customer_id":"' + $musteriId + '","price":30000,"paid_amount":0}')
Bekle "hisse sat" 200 $r
$hisse = $r.Veri.animal.hisseler | Where-Object { $_.share_no -eq 1 } | Select-Object -First 1
$hisseId = $hisse.id
Kontrol "durum = Bekliyor" ($hisse.payment_status -eq "Bekliyor") ("gelen=" + $hisse.payment_status)

Write-Host "`n=== 5) AYRI ODEME UCU (D1) ===" -ForegroundColor Cyan
$r = Cagri -Yol ("/api/dagitim/" + $hisseId + "/odeme") -Yontem "POST" -GovdeJson '{"amount":10000,"method":"Nakit","description":"kismi tahsilat"}'
Bekle "odeme 10.000" 200 $r
Kontrol "durum = Kismi" ($r.Veri.share.payment_status -eq "Kismi") ("kalan=" + $r.Veri.share.kalan)

$r = Cagri -Yol ("/api/dagitim/" + $hisseId + "/odeme") -Yontem "POST" -GovdeJson '{"amount":20000,"method":"Havale"}'
Bekle "odeme 20.000" 200 $r
Kontrol "durum = Odendi" ($r.Veri.share.payment_status -eq "Odendi") ("gelen=" + $r.Veri.share.payment_status)

$r = Cagri -Yol ("/api/dagitim/" + $hisseId + "/odeme") -Yontem "POST" -GovdeJson '{"amount":1,"method":"Nakit"}'
Bekle "tam odenmis hisseye odeme -> 409" 409 $r

$r = Cagri -Yol ("/api/dagitim/" + [guid]::NewGuid().ToString() + "/odeme") -Yontem "POST" -GovdeJson '{"amount":100,"method":"Nakit"}'
Bekle "olmayan hisse -> 404" 404 $r

$r = Cagri -Yol ("/api/dagitim/" + $hisseId + "/odeme") -Yontem "POST" -GovdeJson '{"amount":100,"method":"Kripto"}'
Bekle "gecersiz yontem -> 422" 422 $r

Write-Host "`n=== 6) Raporlar ===" -ForegroundColor Cyan
$r = Cagri -Yol "/api/rapor/ozet"
Bekle "rapor ozet" 200 $r
Write-Host ("     kpi = " + ($r.Veri.kpi | ConvertTo-Json -Compress)) -ForegroundColor DarkGray

$r = Cagri -Yol "/api/rapor/borclular"
Bekle "borclular" 200 $r

$r = Cagri -Yol "/api/rapor/odeme-hareketleri"
Bekle "odeme hareketleri" 200 $r
Kontrol "2 odeme hareketi kayitli" (@($r.Veri.items).Count -eq 2) ("gelen=" + @($r.Veri.items).Count)

$r = Cagri -Yol "/api/muhasebe"
Bekle "muhasebe" 200 $r

$r = Cagri -Yol "/api/dagitim"
Bekle "dagitim listesi" 200 $r
$satir = @($r.Veri.items) | Where-Object { $_.id -eq $hisseId } | Select-Object -First 1
Kontrol "dagitimda fiyat alani dolu" ($null -ne $satir -and [double]$satir.price -eq 30000) ("price=" + $satir.price)

Write-Host "`n=== 7) Etiket ===" -ForegroundColor Cyan
$r = Cagri -Yol ("/api/etiket/" + $hisseId)
Bekle "etiket" 200 $r
Kontrol "etiket asama = Kesimhane" ($r.Veri.etiket.asama -eq "Kesimhane") ("gelen=" + $r.Veri.etiket.asama)

Write-Host "`n=== 8) Yetki (jetonsuz) ===" -ForegroundColor Cyan
$j = $Jeton
$Jeton = ""
$r = Cagri -Yol "/api/musteriler"
Bekle "jetonsuz /api/musteriler -> 401" 401 $r
$Jeton = $j

Write-Host "`n=== 9) TC sifreleme round-trip ===" -ForegroundColor Cyan
$r = Cagri -Yol "/api/musteriler" -Yontem "POST" -GovdeJson ('{"name":"TEST TC MUSTERI","phone":"05004445566","region_id":"' + $bolgeId + '","tc":"10000000146"}')
Bekle "TC'li musteri ekle" 200 $r
$tcMusteriId = $r.Veri.customer.id
$r = Cagri -Yol ("/api/musteriler/" + $tcMusteriId + "?tc=1")
Bekle "musteri detay (tc=1)" 200 $r
Kontrol "TC cozuldu = 10000000146" ($r.Veri.customer.tc -eq "10000000146") ("gelen=" + $r.Veri.customer.tc)

Write-Host "`n=== 10) Kullanici olusturma ===" -ForegroundColor Cyan
$r = Cagri -Yol "/api/kullanicilar" -Yontem "POST" -GovdeJson ('{"email":"test.saha@ornek.com","password":"Test1234!","full_name":"TEST SAHA","role":"saha","region_id":"' + $bolgeId + '"}')
Bekle "saha kullanicisi ekle" 200 $r
$r = Cagri -Yol "/api/kullanicilar"
Bekle "kullanici listesi" 200 $r
Kontrol "test kullanicisi listede" (@($r.Veri.items | Where-Object { $_.email -eq "test.saha@ornek.com" }).Count -eq 1)

$r = Cagri -Yol "/api/kullanicilar" -Yontem "POST" -GovdeJson '{"email":"bolgesiz.saha@ornek.com","password":"Test1234!","full_name":"BOLGESIZ","role":"saha"}'
Bekle "bolgesiz saha -> 422" 422 $r

Write-Host "`n=== OZET ===" -ForegroundColor Cyan
Write-Host ("GECTI: " + $script:gecti + "   KALDI: " + $script:kaldi)
Write-Host ("TEST VERISI: bolge=" + $bolgeId + " musteri=" + $musteriId + " hayvan=" + $hayvanId + " hisse=" + $hisseId)
if ($script:kaldi -gt 0) { exit 1 }
