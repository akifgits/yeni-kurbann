<?php
declare(strict_types=1);

/**
 * Basit doğrulayıcı. Türkçe hata mesajı üretir.
 * Her kural ihlali alan adıyla birlikte toplanır.
 */
final class V
{
    private array $hatalar = [];
    private array $veri;

    public function __construct(array $veri)
    {
        $this->veri = $veri;
    }

    public static function make(array $veri): self
    {
        return new self($veri);
    }

    private function deger(string $alan): mixed
    {
        return $this->veri[$alan] ?? null;
    }

    public function zorunlu(string $alan, string $etiket): self
    {
        $v = $this->deger($alan);
        if ($v === null || (is_string($v) && trim($v) === '') || (is_array($v) && count($v) === 0)) {
            $this->hatalar[$alan] = "{$etiket} zorunludur.";
        }
        return $this;
    }

    public function metin(string $alan, string $etiket, int $min = 1, int $max = 255): self
    {
        $v = $this->deger($alan);
        if ($v === null) {
            return $this;
        }
        if (!is_string($v)) {
            $this->hatalar[$alan] = "{$etiket} metin olmalıdır.";
            return $this;
        }
        $v = trim($v);
        $uzunluk = mb_strlen($v, 'UTF-8');
        if ($uzunluk < $min) {
            $this->hatalar[$alan] = "{$etiket} en az {$min} karakter olmalıdır.";
        } elseif ($uzunluk > $max) {
            $this->hatalar[$alan] = "{$etiket} en fazla {$max} karakter olabilir.";
        }
        return $this;
    }

    public function uuid(string $alan, string $etiket): self
    {
        $v = $this->deger($alan);
        if ($v === null || $v === '') {
            return $this;
        }
        if (!Db::uuidValid((string)$v)) {
            $this->hatalar[$alan] = "{$etiket} geçersiz.";
        }
        return $this;
    }

    public function sayi(string $alan, string $etiket, float $min = 0, ?float $max = null): self
    {
        $v = $this->deger($alan);
        if ($v === null || $v === '') {
            return $this;
        }
        if (!is_numeric($v)) {
            $this->hatalar[$alan] = "{$etiket} sayı olmalıdır.";
            return $this;
        }
        $n = (float)$v;
        if ($n < $min) {
            $this->hatalar[$alan] = "{$etiket} {$min} değerinden küçük olamaz.";
        } elseif ($max !== null && $n > $max) {
            $this->hatalar[$alan] = "{$etiket} {$max} değerinden büyük olamaz.";
        }
        return $this;
    }

    public function secim(string $alan, string $etiket, array $izinli): self
    {
        $v = $this->deger($alan);
        if ($v === null || $v === '') {
            return $this;
        }
        if (!in_array($v, $izinli, true)) {
            $this->hatalar[$alan] = "{$etiket} için geçersiz seçim.";
        }
        return $this;
    }

    public function eposta(string $alan, string $etiket, int $max = 160): self
    {
        $v = $this->deger($alan);
        if ($v === null || trim((string)$v) === '') {
            return $this;
        }
        $s = trim((string)$v);
        if (mb_strlen($s, 'UTF-8') > $max) {
            $this->hatalar[$alan] = "{$etiket} en fazla {$max} karakter olabilir.";
            return $this;
        }
        // FILTER_VALIDATE_EMAIL 'a@b' gibi kısa adresleri kabul eder; en az bir nokta şartı koyuyoruz.
        if (filter_var($s, FILTER_VALIDATE_EMAIL) === false || !str_contains(substr($s, strpos($s, '@')), '.')) {
            $this->hatalar[$alan] = "{$etiket} geçerli bir e-posta adresi olmalıdır.";
        }
        return $this;
    }

    public function telefon(string $alan, string $etiket): self    {
        $v = $this->deger($alan);
        if ($v === null || trim((string)$v) === '') {
            return $this;
        }
        $d = preg_replace('/\D+/', '', (string)$v) ?? '';
        if (strlen($d) < 10 || strlen($d) > 13) {
            $this->hatalar[$alan] = "{$etiket} geçerli bir telefon numarası olmalıdır.";
        }
        return $this;
    }

    public function tarih(string $alan, string $etiket): self
    {
        $v = $this->deger($alan);
        if ($v === null || $v === '') {
            return $this;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$v);
        if (!$d || $d->format('Y-m-d') !== (string)$v) {
            $this->hatalar[$alan] = "{$etiket} GG.AA.YYYY biçiminde geçerli bir tarih olmalıdır.";
        }
        return $this;
    }

    public function ozel(string $alan, string $etiket, callable $kontrol): self
    {
        $sonuc = $kontrol($this->deger($alan), $this->veri);
        if ($sonuc !== true && $sonuc !== null) {
            $this->hatalar[$alan] = is_string($sonuc) ? $sonuc : "{$etiket} geçersiz.";
        }
        return $this;
    }

    /** Hata varsa AppError fırlatır */
    public function dogrula(): array
    {
        if ($this->hatalar !== []) {
            $ilk = reset($this->hatalar);
            throw new AppError((string)$ilk, 422, $this->hatalar);
        }
        return $this->veri;
    }

    public function hatalar(): array
    {
        return $this->hatalar;
    }

    public function gecerliMi(): bool
    {
        return $this->hatalar === [];
    }
}
