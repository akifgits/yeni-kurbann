<?php
declare(strict_types=1);

/**
 * PDO bağlantısı, işlem yardımcıları.
 * Sırlar config.local.php'den gelir; bu dosyada sır YOK.
 */
final class Db
{
    private static ?PDO $pdo = null;

    public static function conn(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $c = Config::get('db');
        if (empty($c['name']) || empty($c['user'])) {
            throw new AppError('Veritabanı yapılandırması eksik (config.local.php).', 503);
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $c['host'],
            (int)($c['port'] ?? 3306),
            $c['name']
        );

        try {
            self::$pdo = new PDO($dsn, $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false, // gerçek prepared statement
                PDO::ATTR_STRINGIFY_FETCHES  => false,
                PDO::ATTR_TIMEOUT            => 5,
            ]);
        } catch (PDOException $e) {
            // Teknik ayrıntı kullanıcıya gitmez; loga yazılır.
            Api::logla($e);
            throw new AppError('Veritabanına şu an ulaşılamıyor. Lütfen sonra tekrar deneyin.', 503);
        }

        // Oturum saat dilimi + mod
        self::$pdo->exec("SET time_zone = '+03:00'");
        self::$pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");

        return self::$pdo;
    }

    /** Parametreli sorgu; her zaman prepared statement kullanır. */
    public static function q(string $sql, array $params = []): PDOStatement
    {
        $st = self::conn()->prepare($sql);
        $st->execute($params);
        return $st;
    }

    /** Tek satır veya null */
    public static function one(string $sql, array $params = []): ?array
    {
        $r = self::q($sql, $params)->fetch();
        return $r === false ? null : $r;
    }

    /** Tüm satırlar */
    public static function all(string $sql, array $params = []): array
    {
        return self::q($sql, $params)->fetchAll();
    }

    /** Tek değer */
    public static function val(string $sql, array $params = []): mixed
    {
        $v = self::q($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** INSERT/UPDATE/DELETE; etkilenen satır sayısı */
    public static function exec(string $sql, array $params = []): int
    {
        return self::q($sql, $params)->rowCount();
    }

    /** İşlem içinde çalıştır; hata olursa geri alır. */
    public static function tx(callable $fn): mixed
    {
        $pdo = self::conn();
        $pdo->beginTransaction();
        try {
            $sonuc = $fn($pdo);
            $pdo->commit();
            return $sonuc;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Kilit aşımı (1205) / kilit çakışması (1213): geçici yoğunluk.
            // Teknik ayrıntı loga gider; kullanıcıya sade Türkçe mesaj döner.
            if ($e instanceof PDOException && in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true)) {
                Api::logla($e);
                throw new AppError('İşlem şu anda yoğun; lütfen birkaç saniye sonra tekrar deneyin.', 409);
            }
            throw $e;
        }
    }

    /** Uygulama UUID'si (MySQL'de uuid() yerine buradayız: tutarlı biçim) */
    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); // v4
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80); // variant
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    public static function uuidValid(?string $v): bool
    {
        return is_string($v) && preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $v
        ) === 1;
    }
}
