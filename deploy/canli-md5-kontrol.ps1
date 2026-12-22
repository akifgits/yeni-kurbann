# Canli-yerel MD5 kapisi (yalniz GET, kimliksiz istek).
# Cerez duvari mantigi: deploy\site-dogrula.ps1 icindeki CerezAl fonksiyonundan uyarlandi.
# Kullanim: powershell -ExecutionPolicy Bypass -File deploy\canli-md5-kontrol.ps1
# Fark varsa exit 1, hepsi ayniysa exit 0.
param(
    [string]$Temel = "https://ckurban.liveblog365.com"
)

$ErrorActionPreference = "Continue"
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

$dosyalar = @(
    "index.html",
    "css/app.css",
    "js/app.js",
    "js/core.js",
    "js/views.js",
    "js/views2.js",
    "js/views3.js",
    "js/tara.js",
    "js/qr-oku.js",
    "js/hisseler.js",
    "js/odemeler.js",
    "js/kesim.js",
    "js/dagitim.js",
    "manifest.webmanifest",
    "mobil.html",
    "js/mobil.js",
    "icons/icon-192.png",
    "icons/icon-512.png",
    "icons/icon-maskable-512.png"
)

$betikKok = $PSScriptRoot
if (-not $betikKok) { $betikKok = (Get-Location).Path }
$repoKok = Split-Path $betikKok -Parent
$yerelKok = Join-Path $repoKok "app\public"

function BaytGetir([string]$url, $kap) {
    $istek = [System.Net.HttpWebRequest]::Create($url)
    $istek.Method = "GET"
    $istek.Timeout = 60000
    $istek.ReadWriteTimeout = 60000
    $istek.UserAgent = "Mozilla/5.0"
    if ($null -ne $kap) { $istek.CookieContainer = $kap }
    $yanit = $istek.GetResponse()
    try {
        $ms = New-Object System.IO.MemoryStream
        $yanit.GetResponseStream().CopyTo($ms)
        return $ms.ToArray()
    } finally {
        $yanit.Close()
    }
}

function CerezAl([string]$url) {
    $kap = New-Object System.Net.CookieContainer
    try {
        $ham = BaytGetir $url $kap
    } catch {
        return $null
    }
    $h = [System.Text.Encoding]::UTF8.GetString($ham)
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

function Md5Hex([byte[]]$baytlar) {
    $md5 = [System.Security.Cryptography.MD5]::Create()
    $ozet = $md5.ComputeHash($baytlar)
    return ([System.BitConverter]::ToString($ozet) -replace "-", "").ToLower()
}

$cerez = CerezAl "$Temel/"
$kap = New-Object System.Net.CookieContainer
if ($cerez) {
    $kap.Add((New-Object System.Net.Cookie("__test", $cerez, "/", ([Uri]$Temel).Host)))
    Write-Output "Cerez duvari cozuldu."
} else {
    Write-Output "Cerez duvari bulunamadi; dogrudan istek deneniyor."
}

Write-Output "Dosya | YerelMD5(12) | CanliMD5(12) | Durum"
$farkSayi = 0
foreach ($rel in $dosyalar) {
    $yerelYol = Join-Path $yerelKok ($rel -replace "/", "\")
    $yerelMd5 = "-"
    $canliMd5 = "-"
    $durum = "AYNI"
    if (Test-Path -LiteralPath $yerelYol) {
        $yerelMd5 = (Get-FileHash -LiteralPath $yerelYol -Algorithm MD5).Hash.ToLower().Substring(0, 12)
    } else {
        $durum = "YEREL_YOK"
    }
    $adres = $Temel + "/" + $rel + "?i=1"
    try {
        $canliBayt = BaytGetir $adres $kap
        $canliMd5 = (Md5Hex $canliBayt).Substring(0, 12)
    } catch {
        $durum = "CANLI_HATA"
    }
    if ($durum -eq "AYNI") {
        if ($yerelMd5 -eq "-" -or $canliMd5 -eq "-" -or $yerelMd5 -ne $canliMd5) { $durum = "FARKLI" }
    }
    if ($durum -ne "AYNI") { $farkSayi++ }
    Write-Output "$rel | $yerelMd5 | $canliMd5 | $durum"
}

if ($farkSayi -gt 0) {
    Write-Output "SONUC: $farkSayi fark/hata var (exit 1)."
    exit 1
}
Write-Output "SONUC: Hepsi ayni (exit 0)."
exit 0
