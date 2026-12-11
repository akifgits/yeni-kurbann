<?php
declare(strict_types=1);

/**
 * Kullanıcı yönetimi. Yalnız admin.
 *
 * Kural: rol/bölge değişikliği anında yetki değişimi demektir → açık oturumlar kapatılır.
 * Kendi kendini silme/rol düşürme engellenir (sistemi kilitlememek için).
 */
final class Users
{
    public static function liste(array $q): array
    {
        Auth::adminZorunlu();

        $kosul = ' WHERE 1=1';
        $params = [];
        if (($q['pasif'] ?? '0') !== '1') {
            $kosul .= ' AND u.is_active = 1';
        }
        $ara = Repo::arama($q['q'] ?? null);
        if ($ara !== null) {
            $kosul .= ' AND (u.email LIKE ? OR u.full_name LIKE ?)';
            $params[] = $ara;
            $params[] = $ara;
        }

        $sayim = "SELECT COUNT(*) FROM users u{$kosul}";
        $liste = "SELECT u.id, u.email, u.full_name, u.role, u.region_id, u.is_active,
                         u.must_change_password, u.failed_attempts, u.locked_until,
                         u.last_login_at, u.created_at, r.name AS bolge_adi
                    FROM users u LEFT JOIN regions r ON r.id = u.region_id
                    {$kosul}
                    ORDER BY u.role, u.full_name, u.email";

        $sonuc = Repo::sayfali($sayim, $liste, $params, $q);

        // Oturum sayısı + kilit durumu
        foreach ($sonuc['items'] as &$u) {
            $u['aktif_oturum'] = (int)Db::val(
                'SELECT COUNT(*) FROM sessions WHERE user_id = ? AND expires_at > NOW()',
                [$u['id']]
            );
            $u['kilitli'] = $u['locked_until'] !== null && $u['locked_until'] > Fmt::now();
            $u['is_active'] = (int)$u['is_active'] === 1;
            $u['must_change_password'] = (int)$u['must_change_password'] === 1;
            unset($u['failed_attempts']);
        }
        unset($u);

        return $sonuc;
    }

    public static function ekle(array $govde): array
    {
        Auth::adminZorunlu();

        $v = V::make($govde)
            ->zorunlu('email', 'E-posta')
            ->eposta('email', 'E-posta')
            ->zorunlu('password', 'Geçici şifre')
            ->metin('password', 'Geçici şifre', 8, 128)
            ->zorunlu('full_name', 'Ad Soyad')
            ->metin('full_name', 'Ad Soyad', 2, 120)
            ->zorunlu('role', 'Rol')
            ->secim('role', 'Rol', ['admin', 'muhasebe', 'saha'])
            ->uuid('region_id', 'Bölge')
            ->dogrula();

        $rol = (string)$v['role'];
        $email = Tr::lower(trim((string)$v['email']));
        $bolgeId = isset($v['region_id']) && $v['region_id'] !== '' ? (string)$v['region_id'] : null;

        // Saha bölgesiz olamaz
        if ($rol === 'saha' && $bolgeId === null) {
            throw new AppError('Saha rolü için bir bölge seçilmelidir.', 422);
        }
        // Saha dışı rollerde bölge tutulmaz
        if ($rol !== 'saha') {
            $bolgeId = null;
        }
        if ($bolgeId !== null && Db::val('SELECT id FROM regions WHERE id = ?', [$bolgeId]) === null) {
            throw new AppError('Seçilen bölge bulunamadı.', 422);
        }

        if (Db::val('SELECT id FROM users WHERE email = ?', [$email]) !== null) {
            throw new AppError('Bu e-posta ile kayıtlı bir kullanıcı zaten var.', 422);
        }

        // Kişiye özel menü izni (opsiyonel)
        $menuler = self::menuDogrula($govde['allowed_menus'] ?? null);

        $id = Db::uuid();
        Db::exec(
            'INSERT INTO users (id, email, password_hash, full_name, role, region_id,
                                allowed_menus, is_active, must_change_password)
             VALUES (?,?,?,?,?,?,?,1,1)',
            [
                $id,
                $email,
                password_hash((string)$v['password'], PASSWORD_BCRYPT),
                trim((string)$v['full_name']),
                $rol,
                $bolgeId,
                $menuler === null ? null : json_encode($menuler, JSON_UNESCAPED_UNICODE),
            ]
        );

        Audit::yaz('kullanici_ekle', 'users', $id, [
            'email' => $email, 'role' => $rol, 'region_id' => $bolgeId,
        ]);

        return self::detay($id);
    }

    public static function detay(string $id): array
    {
        Auth::adminZorunlu();
        $u = Repo::bulVeya404('users', $id);

        unset($u['password_hash']);
        $u['bolge_adi'] = $u['region_id'] !== null
            ? Db::val('SELECT name FROM regions WHERE id = ?', [$u['region_id']])
            : null;
        $u['allowed_menus'] = json_decode($u['allowed_menus'] ?? 'null', true);
        $u['is_active'] = (int)$u['is_active'] === 1;
        $u['oturumlar'] = Db::all(
            'SELECT id, created_at, expires_at, ip, user_agent FROM sessions
              WHERE user_id = ? AND expires_at > NOW() ORDER BY created_at DESC',
            [$id]
        );
        return $u;
    }

    public static function guncelle(string $id, array $govde): array
    {
        Auth::adminZorunlu();
        $eski = Repo::bulVeya404('users', $id);
        $ben = Auth::user()['id'] ?? null;

        $v = V::make($govde)
            ->zorunlu('full_name', 'Ad Soyad')
            ->metin('full_name', 'Ad Soyad', 2, 120)
            ->zorunlu('role', 'Rol')
            ->secim('role', 'Rol', ['admin', 'muhasebe', 'saha'])
            ->uuid('region_id', 'Bölge')
            ->dogrula();

        $rol = (string)$v['role'];
        $bolgeId = isset($v['region_id']) && $v['region_id'] !== '' ? (string)$v['region_id'] : null;

        if ($rol === 'saha' && $bolgeId === null) {
            throw new AppError('Saha rolü için bir bölge seçilmelidir.', 422);
        }
        if ($rol !== 'saha') {
            $bolgeId = null;
        }

        // Kendi rolünü düşürmesin / kendini kilitlemesin
        if ($id === $ben && $eski['role'] === 'admin' && $rol !== 'admin') {
            throw new AppError('Kendi admin rolünüzü kaldıramazsınız.', 409);
        }

        // Son admin korunmalı
        if ($eski['role'] === 'admin' && $rol !== 'admin') {
            $adminSayisi = (int)Db::val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1");
            if ($adminSayisi <= 1) {
                throw new AppError('Sistemde en az bir admin kalmalıdır.', 409);
            }
        }

        $rolDegisti = $eski['role'] !== $rol || $eski['region_id'] !== $bolgeId;
        $menuler = self::menuDogrula($govde['allowed_menus'] ?? null);

        Db::exec(
            'UPDATE users SET full_name = ?, role = ?, region_id = ?, allowed_menus = ? WHERE id = ?',
            [
                trim((string)$v['full_name']),
                $rol,
                $bolgeId,
                $menuler === null ? null : json_encode($menuler, JSON_UNESCAPED_UNICODE),
                $id,
            ]
        );

        // Yetki değiştiyse açık oturumları kapat (yeni yetki bir sonraki girişte geçerli)
        if ($rolDegisti) {
            Db::exec('DELETE FROM sessions WHERE user_id = ?', [$id]);
        }

        Audit::yaz('kullanici_guncelle', 'users', $id, [
            'role' => $rol, 'region_id' => $bolgeId, 'rol_degisti' => $rolDegisti,
        ], ['role' => $eski['role'], 'region_id' => $eski['region_id']]);

        return self::detay($id);
    }

    /** Şifre sıfırlama (admin yapar, kullanıcı ilk girişte değiştirir) */
    public static function sifreSifirla(string $id, array $govde): array
    {
        Auth::adminZorunlu();

        $v = V::make($govde)
            ->zorunlu('password', 'Geçici şifre')
            ->metin('password', 'Geçici şifre', 8, 128)
            ->dogrula();

        $u = Repo::bulVeya404('users', $id);

        Db::exec(
            'UPDATE users SET password_hash = ?, must_change_password = 1,
                    failed_attempts = 0, locked_until = NULL WHERE id = ?',
            [password_hash((string)$v['password'], PASSWORD_BCRYPT), $id]
        );
        Db::exec('DELETE FROM sessions WHERE user_id = ?', [$id]);

        Audit::yaz('sifre_sifirla', 'users', $id, ['email' => $u['email']]);
        return ['ok' => true, 'mesaj' => 'Geçici şifre belirlendi. Kullanıcı ilk girişte değiştirmeli.'];
    }

    /** Kullanıcıyı devre dışı bırak (silmez — denetim izi bozulmasın) */
    public static function devreDisi(string $id): array
    {
        Auth::adminZorunlu();
        $u = Repo::bulVeya404('users', $id);

        if ($id === (Auth::user()['id'] ?? null)) {
            throw new AppError('Kendi hesabınızı devre dışı bırakamazsınız.', 409);
        }
        if ($u['role'] === 'admin') {
            $adminSayisi = (int)Db::val(
                "SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND id <> ?",
                [$id]
            );
            if ($adminSayisi === 0) {
                throw new AppError('Sistemde en az bir admin kalmalıdır.', 409);
            }
        }

        Db::exec('UPDATE users SET is_active = 0 WHERE id = ?', [$id]);
        Db::exec('DELETE FROM sessions WHERE user_id = ?', [$id]);
        Audit::yaz('kullanici_devre_disi', 'users', $id, ['email' => $u['email']]);

        return ['ok' => true];
    }

    public static function aktiflestir(string $id): array
    {
        Auth::adminZorunlu();
        $u = Repo::bulVeya404('users', $id);
        Db::exec('UPDATE users SET is_active = 1, failed_attempts = 0, locked_until = NULL WHERE id = ?', [$id]);
        Audit::yaz('kullanici_aktiflestir', 'users', $id, ['email' => $u['email']]);
        return ['ok' => true];
    }

    /** Kilit açma */
    public static function kilitAc(string $id): array
    {
        Auth::adminZorunlu();
        $u = Repo::bulVeya404('users', $id);
        Db::exec('UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = ?', [$id]);
        Audit::yaz('kilit_ac', 'users', $id, ['email' => $u['email']]);
        return ['ok' => true];
    }

    /** Kullanıcının oturumlarını sonlandır */
    public static function oturumlariKapat(string $id): array
    {
        Auth::adminZorunlu();
        $u = Repo::bulVeya404('users', $id);
        $adet = Db::exec('DELETE FROM sessions WHERE user_id = ?', [$id]);
        Audit::yaz('oturum_kapat', 'users', $id, ['email' => $u['email'], 'adet' => $adet]);
        return ['ok' => true, 'kapatilan' => $adet];
    }

    /**
     * Menü izni doğrulama. null/boş → rolün varsayılanı geçerli.
     * Bilinmeyen menü anahtarı reddedilir.
     */
    public static function menuDogrula(mixed $girdi): ?array
    {
        if ($girdi === null || $girdi === '' || $girdi === []) {
            return null;
        }
        if (!is_array($girdi)) {
            throw new AppError('Menü izni bir liste olmalıdır.', 422);
        }
        $izinli = array_keys(self::MENULER);
        $temiz = [];
        foreach ($girdi as $m) {
            if (!is_string($m) || !in_array($m, $izinli, true)) {
                throw new AppError('Geçersiz menü anahtarı: ' . (is_string($m) ? $m : '?'), 422);
            }
            $temiz[] = $m;
        }
        return $temiz === [] ? null : array_values(array_unique($temiz));
    }

    public const MENULER = [
        'dashboard'   => 'Genel Bakış',
        'customers'   => 'Müşteriler',
        'animals'     => 'Hayvanlar',
        'shares'      => 'Hisseler',
        'payments'    => 'Ödeme Takibi',
        'slaughter'   => 'Kesim Planlama',
        'distribution' => 'Et Dağıtımı',
        'accounting'  => 'Muhasebe',
        'regions'     => 'Bölgeler',
        'reports'     => 'Raporlar',
        'users'       => 'Kullanıcılar',
    ];

    /** Rol başına varsayılan menüler */
    public const ROL_MENU = [
        'admin' => ['dashboard','customers','animals','shares','payments','slaughter',
                    'distribution','accounting','regions','reports','users'],
        'muhasebe' => ['dashboard','customers','animals','shares','payments','slaughter',
                       'distribution','accounting','regions','reports'],
        'saha' => ['dashboard','customers','animals','shares','slaughter','distribution',
                   'regions','reports'],
    ];

    /** Kullanıcının gerçekten göreceği menü */
    public static function etkinMenu(array $u): array
    {
        $ozel = json_decode($u['allowed_menus'] ?? 'null', true);
        if (is_array($ozel) && $ozel !== []) {
            return array_values(array_intersect($ozel, array_keys(self::MENULER)));
        }
        return self::ROL_MENU[$u['role']] ?? [];
    }
}
