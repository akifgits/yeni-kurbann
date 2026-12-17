<?php
declare(strict_types=1);

/**
 * Veritabanı yedeği (SQL dökümü).
 *
 * Neden var: canlıda geçici betik yöntemi çerez duvarına takıldığı için yedek
 * alınamadı (2026-12-17). Bu uç yedeği panel içinden, oturum doğrulamalı olarak
 * indirir; phpMyAdmin'e bağımlı değildir.
 *
 * İlkeler:
 *  - Yalnız admin (Auth::adminZorunlu).
 *  - Çıktı akışlı üretilir: tablo tablo, satırlar 100'lük INSERT parçalarıyla
 *    echo + flush; tam döküm bellekte tutulmaz (sorgu tamponsuz okunur).
 *  - Üretilen (GENERATED) kolonlar INSERT'e yazılmaz; geri yükleme reddeder.
 *  - İkili veriler (TC şifreli metin, IP) geçerli UTF-8 değilse HEX yazılır.
 *  - Hata ayrıntısı kullanıcıya gitmez; Api::logla ile loga yazılır.
 *  - İndirme Audit::yaz('yedek_indir') ile kaydedilir; kimlik/şifre yazılmaz.
 */
final class Backup
{
    /** INSERT başına satır sayısı */
    private const PARCA = 100;

    /** GET /api/admin/yedek gövdesi (akışlı; değer döndürmez) */
    public static function indir(): void
    {
        Auth::adminZorunlu();
        $pdo = Db::conn();

        try {
            $tablolar = array_map(
                static fn(array $s): string => (string)reset($s),
                $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll()
            );
            sort($tablolar);
            $tetikler = $pdo->query(
                'SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION,
                        EVENT_OBJECT_TABLE, ACTION_STATEMENT
                   FROM information_schema.TRIGGERS
                  WHERE TRIGGER_SCHEMA = DATABASE()
                  ORDER BY TRIGGER_NAME'
            )->fetchAll();
        } catch (Throwable $e) {
            Api::logla($e);
            throw new AppError('Yedek oluşturulamadı. Lütfen tekrar deneyin.', 500);
        }

        $dosya = 'yedek_' . Fmt::today() . '.sql';
        if (!headers_sent()) {
            header('Content-Type: application/sql; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $dosya . '"');
            header('Cache-Control: no-store');
        }

        // Sunucu çıktı tamponlarını kapat: parçalar istemciye hemen gitsin.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        @set_time_limit(0);

        try {
            self::yaz("SET NAMES utf8mb4;\n");
            self::yaz("SET FOREIGN_KEY_CHECKS=0;\n\n");
            self::yaz("-- ÇATI Kurban veritabanı yedeği\n");
            self::yaz('-- Tarih: ' . Fmt::now() . "\n\n");

            foreach ($tablolar as $tablo) {
                self::tablo($pdo, $tablo);
            }

            foreach ($tetikler as $t) {
                self::tetik($t);
            }

            self::yaz("SET FOREIGN_KEY_CHECKS=1;\n");
        } catch (Throwable $e) {
            // Yarıda kalan döküm: ham ayrıntı istemciye gitmez, loga yazılır.
            Api::logla($e);
            self::yaz("\n-- YEDEK TAMAMLANAMADI\n");
            try {
                Audit::yaz('yedek_indir', 'database', null, ['basari' => false]);
            } catch (Throwable $e2) {
                Api::logla($e2);
            }
            return;
        }

        try {
            Audit::yaz('yedek_indir', 'database', null, [
                'dosya'    => $dosya,
                'tablolar' => count($tablolar),
                'tetikler' => count($tetikler),
            ]);
        } catch (Throwable $e) {
            // Denetim yazılamasa da indirilen döküm bozulmasın.
            Api::logla($e);
        }
    }

    // ------------------------------------------------------------------
    // İç üretim
    // ------------------------------------------------------------------

    /** Tek tablo: DROP + CREATE + satırlar */
    private static function tablo(PDO $pdo, string $tablo): void
    {
        $ad = self::kimlik($tablo);

        $create = $pdo->query("SHOW CREATE TABLE {$ad}")->fetch(PDO::FETCH_ASSOC);
        $sql = is_array($create) ? ($create['Create Table'] ?? null) : null;
        if (!is_string($sql) || $sql === '') {
            throw new RuntimeException('CREATE TABLE alınamadı: ' . $tablo);
        }

        // Üretilen kolonlar INSERT listesine giremez (geri yükleme hata verir).
        $kolonlar = [];
        foreach ($pdo->query("SHOW COLUMNS FROM {$ad}")->fetchAll() as $k) {
            if (stripos((string)($k['Extra'] ?? ''), 'GENERATED') !== false) {
                continue;
            }
            $kolonlar[] = (string)$k['Field'];
        }

        self::yaz("-- Tablo: {$tablo}\n");
        self::yaz("DROP TABLE IF EXISTS {$ad};\n");
        self::yaz($sql . ";\n\n");

        if ($kolonlar === []) {
            return;
        }

        $secim = implode(',', array_map(static fn(string $k): string => self::kimlik($k), $kolonlar));

        // Tamponsuz sorgu: büyük tabloda bile tüm satırlar belleğe dolmaz.
        $tampon = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $st = $pdo->query("SELECT {$secim} FROM {$ad}");
            $parca = [];
            while (($satir = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
                $parca[] = '(' . implode(',', array_map(
                    static fn(mixed $v): string => self::deger($pdo, $v),
                    array_values($satir)
                )) . ')';
                if (count($parca) >= self::PARCA) {
                    self::insert($ad, $kolonlar, $parca);
                    $parca = [];
                }
            }
            $st->closeCursor();
            if ($parca !== []) {
                self::insert($ad, $kolonlar, $parca);
            }
        } finally {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, (bool)$tampon);
        }

        self::yaz("\n");
    }

    /** Bir INSERT parçası */
    private static function insert(string $ad, array $kolonlar, array $satirlar): void
    {
        $secim = implode(',', array_map(static fn(string $k): string => self::kimlik($k), $kolonlar));
        self::yaz("INSERT INTO {$ad} ({$secim}) VALUES\n" . implode(",\n", $satirlar) . ";\n");
    }

    /** Tek değeri SQL sabitine çevir */
    private static function deger(PDO $pdo, mixed $v): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_int($v)) {
            return (string)$v;
        }
        if (is_float($v)) {
            return var_export($v, true);
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        $s = (string)$v;
        // Geçersiz UTF-8 = ikili veri (ör. TC şifreli metin, IP): HEX yaz.
        if (!mb_check_encoding($s, 'UTF-8')) {
            return "X'" . bin2hex($s) . "'";
        }
        return $pdo->quote($s);
    }

    /** Tetikleyici: DROP + CREATE (gövde ; içerebildiği için DELIMITER ;;) */
    private static function tetik(array $t): void
    {
        $ad = self::kimlik((string)$t['TRIGGER_NAME']);
        $tablo = self::kimlik((string)$t['EVENT_OBJECT_TABLE']);
        $zaman = strtoupper((string)$t['ACTION_TIMING']);
        $olay = strtoupper((string)$t['EVENT_MANIPULATION']);
        $govde = rtrim(trim((string)$t['ACTION_STATEMENT']), ';');

        self::yaz("-- Tetikleyici: {$t['TRIGGER_NAME']}\n");
        self::yaz("DROP TRIGGER IF EXISTS {$ad};\n");
        self::yaz("DELIMITER ;;\n");
        self::yaz("CREATE TRIGGER {$ad} {$zaman} {$olay} ON {$tablo} FOR EACH ROW\n{$govde};;\n");
        self::yaz("DELIMITER ;\n\n");
    }

    /** Tanımlayıcıyı ters tırnakla kaçır */
    private static function kimlik(string $ad): string
    {
        return '`' . str_replace('`', '``', $ad) . '`';
    }

    /** Parça yaz + hemen gönder */
    private static function yaz(string $metin): void
    {
        echo $metin;
        flush();
    }
}
