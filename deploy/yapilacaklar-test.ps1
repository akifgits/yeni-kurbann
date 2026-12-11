# Panel yapilacaklar listesi (SIRADA SENDE) canli testi.
# ASCII-only: PowerShell 5.1 BOM'suz dosyayi ANSI sanip Turkce karakteri bozuyor.
# Kullanim: powershell -File deploy\yapilacaklar-test.ps1 -Eposta <mail> -Sifre <sifre>
param(
    [Parameter(Mandatory = $true)][string]$Eposta,
    [Parameter(Mandatory = $true)][string]$Sifre,
    [string]$Temel = "https://ckurban.liveblog365.com"
)

$ErrorActionPreference = "Stop"
$betik = Join-Path $PSScriptRoot "site-dogrula.ps1"
$gecici = Join-Path $env:TEMP "ck-yap"
New-Item -ItemType Directory -Force -Path $gecici | Out-Null

$script:gecti = 0
$script:kaldi = 0

function Cagri {
    param([string]$Yol, [string]$Yontem = "GET", [string]$Govde = "", [string]$Jeton = "")
    $arg = @("-ExecutionPolicy", "Bypass", "-File", $betik, "-Yol", $Yol, "-Yontem", $Yontem, "-Temel", $Temel)
    if ($Jeton -ne "") { $arg += @("-Jeton", $Jeton) }
    if ($Govde -ne "") {
        $dosya = Join-Path $gecici ((Get-Random).ToString() + ".json")
        [System.IO.File]::WriteAllText($dosya, $Govde, (New-Object System.Text.UTF8Encoding($false)))
        $arg += @("-GovdeDosya", $dosya)
    }
    $cikti = & powershell @arg 2>&1 | ForEach-Object { "$_" }
    $kod = 0; $govde = ""; $basladi = $false
    foreach ($satir in $cikti) {
        if ($satir -match '^HTTP (\d+)$') { $kod = [int]$Matches[1]; $basladi = $true; continue }
        if ($basladi) { $govde += $satir }
    }
    $veri = $null
    if ($govde -ne "") { try { $veri = $govde | ConvertFrom-Json } catch { $veri = $null } }
    return [pscustomobject]@{ Kod = $kod; Veri = $veri; Ham = $govde }
}

function Kontrol {
    param([string]$Ad, [bool]$Dogru, [string]$Ek = "")
    if ($Dogru) { $script:gecti++; Write-Host ("  OK   {0} {1}" -f $Ad, $Ek) -ForegroundColor Green }
    else { $script:kaldi++; Write-Host ("  FAIL {0} {1}" -f $Ad, $Ek) -ForegroundColor Red }
}

Write-Host "`n=== Giris ===" -ForegroundColor Cyan
$g = Cagri -Yol "/api/giris" -Yontem "POST" -Govde ('{"email":"' + $Eposta + '","password":"' + $Sifre + '"}')
Kontrol "giris" ($g.Kod -eq 200) ("HTTP " + $g.Kod)
$jeton = $g.Veri.token
if (-not $jeton) { Write-Host "Jeton alinamadi, duruldu." -ForegroundColor Red; exit 1 }

Write-Host "`n=== Liste ===" -ForegroundColor Cyan
$r = Cagri -Yol "/api/yapilacaklar" -Jeton $jeton
Kontrol "liste 200" ($r.Kod -eq 200) ("HTTP " + $r.Kod)
$ilkAdet = @($r.Veri.items).Count
Kontrol "4 baslangic maddesi" ($ilkAdet -eq 4) ("gelen=" + $ilkAdet)
Kontrol "ozet.toplam dogru" ($r.Veri.ozet.toplam -eq $ilkAdet) ("gelen=" + $r.Veri.ozet.toplam)
Kontrol "UTF-8 bozulmadi (Tarayicidan)" ($r.Veri.items[0].item -like "*Taray*c*dan*") ("gelen=" + $r.Veri.items[0].item)

Write-Host "`n=== Ekleme ===" -ForegroundColor Cyan
$r = Cagri -Yol "/api/yapilacaklar" -Yontem "POST" -Jeton $jeton -Govde '{"item":"TEST MADDESI","note":"canli test","link":"raporlar"}'
Kontrol "madde ekle" ($r.Kod -eq 200) ("HTTP " + $r.Kod)
$yeniId = $r.Veri.item.id
$r = Cagri -Yol "/api/yapilacaklar" -Jeton $jeton
Kontrol "liste 5 madde" (@($r.Veri.items).Count -eq 5) ("gelen=" + @($r.Veri.items).Count)

Write-Host "`n=== Dogrulama hatalari ===" -ForegroundColor Cyan
$r = Cagri -Yol "/api/yapilacaklar" -Yontem "POST" -Jeton $jeton -Govde '{"item":""}'
Kontrol "bos madde 422" ($r.Kod -eq 422) ("HTTP " + $r.Kod)
$r = Cagri -Yol "/api/yapilacaklar" -Yontem "POST" -Jeton $jeton -Govde '{"item":"X","link":"olmayan-sayfa"}'
Kontrol "gecersiz baglanti 422" ($r.Kod -eq 422) ("HTTP " + $r.Kod)

Write-Host "`n=== Tamamla / geri al ===" -ForegroundColor Cyan
$r = Cagri -Yol ("/api/yapilacaklar/" + $yeniId + "/tamamla") -Yontem "POST" -Jeton $jeton
Kontrol "tamamla" ($r.Kod -eq 200 -and $null -ne $r.Veri.item.done_at) ("done_at=" + $r.Veri.item.done_at)
$r = Cagri -Yol "/api/yapilacaklar" -Jeton $jeton
Kontrol "ozet.biten = 1" ($r.Veri.ozet.biten -eq 1) ("gelen=" + $r.Veri.ozet.biten)
Kontrol "biten madde sona dustu" ($r.Veri.items[-1].id -eq $yeniId) ("son=" + $r.Veri.items[-1].item)
$r = Cagri -Yol ("/api/yapilacaklar/" + $yeniId + "/tamamla") -Yontem "POST" -Jeton $jeton
Kontrol "geri al" ($r.Kod -eq 200 -and $null -eq $r.Veri.item.done_at)

Write-Host "`n=== Duzenleme ===" -ForegroundColor Cyan
$r = Cagri -Yol ("/api/yapilacaklar/" + $yeniId) -Yontem "PUT" -Jeton $jeton -Govde '{"item":"TEST MADDESI (duzenlendi)","link":""}'
Kontrol "duzenle" ($r.Kod -eq 200 -and $r.Veri.item.item -eq "TEST MADDESI (duzenlendi)") ("gelen=" + $r.Veri.item.item)
Kontrol "bos link null oldu" ($null -eq $r.Veri.item.link)

Write-Host "`n=== Yetki ===" -ForegroundColor Cyan
$r = Cagri -Yol "/api/yapilacaklar"
Kontrol "jetonsuz 401" ($r.Kod -eq 401) ("HTTP " + $r.Kod)
$r = Cagri -Yol ("/api/yapilacaklar/" + [guid]::NewGuid().ToString()) -Yontem "PUT" -Jeton $jeton -Govde '{"item":"yok"}'
Kontrol "olmayan madde 404" ($r.Kod -eq 404) ("HTTP " + $r.Kod)

Write-Host "`n=== Silme ===" -ForegroundColor Cyan
$r = Cagri -Yol ("/api/yapilacaklar/" + $yeniId) -Yontem "DELETE" -Jeton $jeton
Kontrol "sil" ($r.Kod -eq 200) ("HTTP " + $r.Kod)
$r = Cagri -Yol "/api/yapilacaklar" -Jeton $jeton
Kontrol "liste 4'e dondu" (@($r.Veri.items).Count -eq 4) ("gelen=" + @($r.Veri.items).Count)

Write-Host "`n=== OZET ===" -ForegroundColor Cyan
Write-Host ("GECTI: " + $script:gecti + "   KALDI: " + $script:kaldi)
if ($script:kaldi -gt 0) { exit 1 }
