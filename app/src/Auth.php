<?php
declare(strict_types=1);

/**
 * Oturum + yetki.
 *
 * MySQL'de RLS yok → yetki burada merkezîleşir.
 * KURAL: her sorgu Auth::scope() çıktısını kullanmalı. Elle "WHERE region_id=?"
 * yazmak unutulmaya açıktır; bu yüzden scope() metin + parametre döndürür.
 */
final class Auth
{
    private static ?array $kullanici = null;

    // ---------------------------------------------------------
    // Oturum
    // ---------------------------------------------------------
    public static function login(string $email, string $sifre): array
    {
        $email = Tr::lower(trim($email));
        $u = Db::one('SELECT * FROM users WHERE email = ? LIMIT 1', [$email]);

        // Zamanlama saldırısını azaltmak için kullanıcı yoksa da hash çalıştır
        if ($u === null) {
            password_verify($sifre, '$2y$10$invalidinvalidinvalidinvalidinvalidinvalidinvalidinvalidi');
            throw new AppError('E-posta veya şifre hatalı.', 401);
        }
        if ((int)$u['is_active'] !== 1) {
            throw new AppError('Bu hesap devre dışı.', 403);
        }
        if ($u['locked_until'] !== null && $u['locked_until'] > Fmt::now()) {
            throw new AppError('Çok fazla hatalı deneme. Lütfen sonra tekrar deneyin.', 429);
        }
        if (!password_verify($sifre, $u['password_hash'])) {
            self::hataliDeneme($u['id'], (int)$u['failed_attempts']);
            throw new AppError('E-posta veya şifre hatalı.', 401);
        }

        // Başarılı
        Db::exec('UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login_at = ? WHERE id = ?',
            [Fmt::now(), $u['id']]);

        $token = bin2hex(random_bytes(32));
        $suresi = (int)Config::get('app.session_hours', 12);
        Db::exec(
            'INSERT INTO sessions (id, user_id, expires_at, ip, user_agent) VALUES (?,?,?,?,?)',
            [
                hash('sha256', $token),
                $u['id'],
                (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))
                    ->modify("+{$suresi} hours")->format('Y-m-d H:i:s'),
                @inet_pton($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0') ?: null,
                mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250),
            ]
        );

        Audit::yaz('giris', 'users', $u['id'], ['basari' => true]);
        return ['token' => $token, 'user' => self::publicUser($u)];
    }

    private static function hataliDeneme(string $id, int $mevcut): void
    {
        $yeni = $mevcut + 1;
        $kilit = null;
        if ($yeni >= 5) {
            $kilit = (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))
                ->modify('+15 minutes')->format('Y-m-d H:i:s');
        }
        Db::exec('UPDATE users SET failed_attempts = ?, locked_until = ? WHERE id = ?', [$yeni, $kilit, $id]);
    }

    public static function logout(string $token): void
    {
        Db::exec('DELETE FROM sessions WHERE id = ?', [hash('sha256', $token)]);
    }

    /** İsteği doğrular; kullanıcıyı döndürür. Yoksa AppError(401). */
    public static function require(): array
    {
        if (self::$kullanici !== null) {
            return self::$kullanici;
        }

        $token = self::bearer();
        if ($token === null) {
            throw new AppError('Oturum bulunamadı, lütfen giriş yapın.', 401);
        }

        $u = Db::one(
            'SELECT u.* FROM sessions s JOIN users u ON u.id = s.user_id
              WHERE s.id = ? AND s.expires_at > NOW() AND u.is_active = 1 LIMIT 1',
            [hash('sha256', $token)]
        );
        if ($u === null) {
            throw new AppError('Oturum süresi doldu, lütfen tekrar giriş yapın.', 401);
        }

        self::$kullanici = $u;
        return $u;
    }

    public static function user(): ?array
    {
        return self::$kullanici;
    }

    private static function bearer(): ?string
    {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if ($h === '' && function_exists('getallheaders')) {
            $all = getallheaders();
            $h = $all['Authorization'] ?? $all['authorization'] ?? '';
        }
        if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', (string)$h, $m)) {
            return $m[1];
        }
        return null;
    }

    public static function publicUser(array $u): array
    {
        return [
            'id'        => $u['id'],
            'email'     => $u['email'],
            'full_name' => $u['full_name'],
            'role'      => $u['role'],
            'region_id' => $u['region_id'],
            'allowed_menus' => json_decode($u['allowed_menus'] ?? 'null', true),
            'must_change_password' => (int)($u['must_change_password'] ?? 0) === 1,
        ];
    }

    // ---------------------------------------------------------
    // Yetki
    // ---------------------------------------------------------
    public static function rol(): string
    {
        return (string)(self::require()['role']);
    }

    public static function adminMi(): bool
    {
        return self::rol() === 'admin';
    }

    public static function finansMi(): bool
    {
        return in_array(self::rol(), ['admin', 'muhasebe'], true);
    }

    public static function bolge(): ?string
    {
        $r = self::require()['region_id'] ?? null;
        return $r === '' ? null : $r;
    }

    /** Admin değilse 403 */
    public static function adminZorunlu(): void
    {
        if (!self::adminMi()) {
            throw new AppError('Bu işlem için admin yetkisi gerekir.', 403);
        }
    }

    /** Admin veya muhasebe değilse 403 */
    public static function finansZorunlu(): void
    {
        if (!self::finansMi()) {
            throw new AppError('Bu işlem için mali yetki gerekir.', 403);
        }
    }

    /** TC tam değerini yalnız admin görebilir. */
    public static function tcGorebilirMi(): bool
    {
        return self::adminMi();
    }

    /**
     * Bölge kapsamı.
     * Admin: her satır.  Saha: yalnız kendi bölgesi.  Muhasebe: her satır (TC hariç).
     *
     * @param string $kolon bölge kolonunun SQL ifadesi, ör. "c.region_id"
     * @return array{0:string,1:array} [eklenecek SQL parçası, parametreler]
     */
    public static function scope(string $kolon): array
    {
        if (self::rol() === 'saha') {
            $b = self::bolge();
            if ($b === null) {
                // Bölgesi olmayan saha hiçbir şey görmez (şema da bunu engelliyor)
                return [' AND 1 = 0', []];
            }
            return [" AND {$kolon} = ?", [$b]];
        }
        return ['', []];
    }
}
