<?php
declare(strict_types=1);

/** Uygulama hatası: kullanıcıya gösterilecek Türkçe mesaj + HTTP kodu */
final class AppError extends RuntimeException
{
    public function __construct(
        string $mesaj,
        public readonly int $httpKod = 400,
        public readonly array $ayrinti = []
    ) {
        parent::__construct($mesaj);
    }
}
