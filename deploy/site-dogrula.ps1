# Canli site dogrulama — ProFreeHost "aes.js" cerez duvari nedeniyle
# normal curl/Invoke-WebRequest 000/HTML doner. Bu betik duvari cozer.
# Kullanim: powershell -ExecutionPolicy Bypass -File deploy\site-dogrula.ps1 [-Yol /api/saglik]
param(
    [string]$Temel = "https://ckurban.liveblog365.com",
    [string]$Yol = "/api/saglik",
    [string]$Yontem = "GET",
    [string]$Govde = "",
    [string]$GovdeDosya = "",
    [string]$Jeton = "",
    [string]$EkBaslik = ""
)

$ErrorActionPreference = "Stop"
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

function CerezAl([string]$url) {
    $r = Invoke-WebRequest -Uri $url -TimeoutSec 40 -UseBasicParsing
    $h = $r.Content
    $eslesme = [regex]::Matches($h, 'toNumbers\("([0-9a-f]+)"\)')
    if ($eslesme.Count -lt 3) { return $null }
    $anahtar = $eslesme[0].Groups[1].Value
    $iv      = $eslesme[1].Groups[1].Value
    $sifre   = $eslesme[2].Groups[1].Value

    $aes = [System.Security.Cryptography.Aes]::Create()
    $aes.Mode = [System.Security.Cryptography.CipherMode]::CBC
    $aes.Padding = [System.Security.Cryptography.PaddingMode]::None
    $aes.Key = [byte[]]($anahtar -split '(..)' | Where-Object { $_ } | ForEach-Object { [Convert]::ToByte($_, 16) })
    $aes.IV  = [byte[]]($iv -split '(..)' | Where-Object { $_ } | ForEach-Object { [Convert]::ToByte($_, 16) })
    $cozucu = $aes.CreateDecryptor()
    $bayt = [byte[]]($sifre -split '(..)' | Where-Object { $_ } | ForEach-Object { [Convert]::ToByte($_, 16) })
    $acik = $cozucu.TransformFinalBlock($bayt, 0, $bayt.Length)
    return -join ($acik | ForEach-Object { $_.ToString("x2") })
}

$cerez = CerezAl "$Temel/"
if ($null -eq $cerez) { Write-Host "Cerez duvari bulunamadi; dogrudan istek deneniyor." -ForegroundColor Yellow }
else { Write-Host "Cerez duvari cozuldu." -ForegroundColor DarkGray }

$oturum = $null
if ($cerez) {
    $oturum = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $oturum.Cookies.Add((New-Object System.Net.Cookie("__test", $cerez, "/", ([Uri]$Temel).Host)))
}

$ayrac = "?"
if ($Yol.Contains("?")) { $ayrac = "&" }
$adres = "$Temel$Yol" + $ayrac + "i=1"
$p = @{ Uri = $adres; TimeoutSec = 60; UseBasicParsing = $true; Method = $Yontem }
if ($oturum) { $p.WebSession = $oturum }
if ($GovdeDosya -ne "") {
    # Bayt olarak gonder: PowerShell 5.1 metin gövdeyi latin1'e cevirip Turkce karakterleri bozuyor
    $tamYol = (Resolve-Path $GovdeDosya).Path
    $p.Body = [System.IO.File]::ReadAllBytes($tamYol)
    $p.ContentType = "application/json; charset=utf-8"
}
if ($Jeton -ne "") { $p.Headers = @{ Authorization = "Bearer $Jeton" } }
if ($EkBaslik -ne "") {
    $parca = $EkBaslik -split ':', 2
    if ($parca.Count -eq 2) {
        if (-not $p.Headers) { $p.Headers = @{} }
        $p.Headers[$parca[0].Trim()] = $parca[1].Trim()
    }
}
if ($Yontem -ne "GET" -and $Govde -ne "" -and $GovdeDosya -eq "") {
    $p.Body = $Govde
    $p.ContentType = "application/json; charset=utf-8"
}

try {
    $r = Invoke-WebRequest @p
    Write-Host ("HTTP " + [int]$r.StatusCode) -ForegroundColor Green
    $r.Content
} catch {
    $yanit = $_.Exception.Response
    if ($yanit -ne $null) {
        $kod = [int]$yanit.StatusCode
        $okuyucu = New-Object System.IO.StreamReader($yanit.GetResponseStream())
        Write-Host ("HTTP " + $kod) -ForegroundColor Yellow
        $okuyucu.ReadToEnd()
    } else {
        Write-Host ("BAGLANTI HATASI: " + $_.Exception.Message) -ForegroundColor Red
        exit 1
    }
}
