<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Hak akses berbasis peran + penyesuaian per pengguna (meniru modul Hak Akses di sistem stok).
 * Urutan keputusan untuk kunci "modul.aksi": Super Admin (selalu boleh) → penyesuaian pengguna (deny/allow) → bawaan peran (config/permissions.php).
 * Kunci yang tidak ada di katalog = tidak ada yang boleh kecuali Super Admin (fail closed).
 */
final class Permissions
{
    private static ?array $cfg = null;
    /** @var array<int,array<string,string>> */
    private static array $overrides = [];

    public static function config(): array
    {
        return self::$cfg ??= require APP_ROOT . '/config/permissions.php';
    }

    /** @return array<string,string> kunci peran => label */
    public static function roles(): array
    {
        return self::config()['roles'];
    }

    public static function roleLabel(string $role): string
    {
        return self::roles()[$role] ?? ucfirst($role);
    }

    public static function isRole(string $role): bool
    {
        return isset(self::roles()[$role]);
    }

    /** @return string[] semua kunci "modul.aksi" yang ada di katalog */
    public static function keys(): array
    {
        $k = [];
        foreach (self::config()['modules'] as $m => $def) {
            foreach (array_keys($def['actions']) as $a) {
                $k[] = $m . '.' . $a;
            }
        }
        return $k;
    }

    public static function exists(string $key): bool
    {
        [$m, $a] = array_pad(explode('.', $key, 2), 2, '');
        return isset(self::config()['modules'][$m]['actions'][$a]);
    }

    /** Apakah PERAN (tanpa penyesuaian pengguna) boleh. */
    public static function roleAllows(string $role, string $key): bool
    {
        if ($role === 'super_admin') {
            return true;
        }
        [$m, $a] = array_pad(explode('.', $key, 2), 2, '');
        return in_array($role, self::config()['modules'][$m]['actions'][$a] ?? [], true);
    }

    /** @return array<string,string> penyesuaian pengguna: kunci => 'allow'|'deny' (hanya kunci yang masih ada di katalog) */
    public static function overrides(int $userId): array
    {
        if (!isset(self::$overrides[$userId])) {
            $map = [];
            foreach (Db::all('SELECT perm_key, effect FROM user_permissions WHERE user_id = ?', [$userId]) as $r) {
                if (self::exists((string) $r['perm_key'])) {
                    $map[(string) $r['perm_key']] = (string) $r['effect'];
                }
            }
            self::$overrides[$userId] = $map;
        }
        return self::$overrides[$userId];
    }

    public static function forget(int $userId): void
    {
        unset(self::$overrides[$userId]);
    }

    /** Boleh tidaknya pengguna (baris users: id, role) melakukan $key. */
    public static function can(?array $user, string $key): bool
    {
        if (!$user) {
            return false;
        }
        $role = (string) ($user['role'] ?? '');
        if ($role === 'super_admin') {
            return true;
        }
        if (!self::exists($key) || !self::isRole($role)) {
            return false;
        }
        $ov = self::overrides((int) $user['id'])[$key] ?? null;
        if ($ov === 'deny') {
            return false;
        }
        if ($ov === 'allow') {
            return true;
        }
        return self::roleAllows($role, $key);
    }

    /** Salah satu dari beberapa kunci (dipisah | di rute: "perm:a.b|c.d"). */
    public static function canAny(?array $user, array $keys): bool
    {
        foreach ($keys as $k) {
            if (self::can($user, $k)) {
                return true;
            }
        }
        return false;
    }

    /** Hak efektif satu pengguna untuk semua kunci katalog (dasar tampilan matriks): kunci => bool. */
    public static function effective(string $role, array $overrides): array
    {
        $out = [];
        foreach (self::keys() as $k) {
            $ov = $overrides[$k] ?? null;
            $out[$k] = $role === 'super_admin' || ($ov === 'allow' ? true : ($ov === 'deny' ? false : self::roleAllows($role, $k)));
        }
        return $out;
    }
}
