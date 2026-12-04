<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Page;
use App\Core\Permissions;
use App\Core\Response;
use App\Services\Audit;

/** Manajemen pengguna (hanya Super Admin). Tidak ada registrasi publik. Password sementara hanya ditampilkan sekali. */
final class UserController extends Controller
{
    /** Password default = username + "123"; tidak dipaksa diganti (must_change_password = 0). */
    private function tempPassword(string $username): string
    {
        return $username . '123';
    }

    public function index(): Response
    {
        Page::set(['title' => 'Pengguna', 'subtitle' => 'Kelola akun, peran (Super Admin / Accounting / Viewer), dan hak akses per pengguna']);
        $cred = $_SESSION['new_credentials'] ?? null;
        unset($_SESSION['new_credentials']);
        $users = Db::all('SELECT id, username, full_name, role, status, must_change_password, last_login_at, created_at FROM users ORDER BY role DESC, username');
        $custom = [];
        foreach (Db::all('SELECT DISTINCT user_id FROM user_permissions') as $c) {
            $custom[(int) $c['user_id']] = true;
        }
        return $this->view('users/index', ['users' => $users, 'cred' => $cred, 'me' => (int) $this->user()['id'], 'custom' => $custom, 'roles' => Permissions::roles()]);
    }

    public function create(): Response
    {
        $username = strtolower(trim($this->req->str('username')));
        $name = mb_substr(trim($this->req->str('full_name')), 0, 120);
        $role = $this->req->str('role');
        if (!preg_match('/^[a-z0-9._-]{3,50}$/', $username) || $name === '' || !Permissions::isRole($role)) {
            $this->flash('error', 'Username 3–50 karakter (huruf kecil, angka, titik, garis bawah, strip), nama, dan peran wajib valid.');
            return $this->redirect('/users');
        }
        if (Db::val('SELECT id FROM users WHERE username = ?', [$username])) {
            $this->flash('error', 'Username sudah dipakai.');
            return $this->redirect('/users');
        }
        $pw = $this->tempPassword($username);
        Db::tx(function () use ($username, $name, $role, $pw) {
            $id = Db::insert('users', ['username' => $username, 'full_name' => $name, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => $role, 'status' => 'active', 'must_change_password' => 0]);
            Audit::log('user_create', 'user', (string) $id, "Buat akun $username ($role)", null, ['username' => $username, 'full_name' => $name, 'role' => $role]);
        });
        $_SESSION['new_credentials'] = ['username' => $username, 'password' => $pw];
        return $this->redirect('/users');
    }

    private function target(string $id): array
    {
        $u = Db::one('SELECT * FROM users WHERE id = ?', [(int) $id]);
        if (!$u) {
            throw new HttpException('Pengguna tidak ditemukan.', 404);
        }
        return $u;
    }

    private function activeAdmins(int $excludeId): int
    {
        return (int) Db::val("SELECT COUNT(*) FROM users WHERE role = 'super_admin' AND status = 'active' AND id <> ?", [$excludeId]);
    }

    /** Formulir Ubah pengguna: data akun, peran, dan penyesuaian hak akses per pengguna (meniru Edit User di sistem stok). */
    public function edit(string $id): Response
    {
        $u = $this->target($id);
        return $this->accessView($u, Permissions::overrides((int) $u['id']), []);
    }

    private function accessView(array $u, array $overrides, array $errors, int $status = 200): Response
    {
        $cfg = Permissions::config();
        Page::set(['title' => 'Ubah pengguna', 'subtitle' => $u['username'], 'scripts' => ['user-access.js'],
            'tabs' => [['href' => url('/users'), 'label' => '‹ Pengguna', 'active' => false]]]);
        // matriks bawaan tiap peran, dipakai skrip untuk menandai baris yang berbeda dari bawaan & mereset saat peran diganti
        $matrix = [];
        foreach (array_keys(Permissions::roles()) as $role) {
            foreach (Permissions::keys() as $k) {
                $matrix[$role][$k] = Permissions::roleAllows($role, $k);
            }
        }
        $r = $this->view('users/edit', ['u' => $u, 'me' => (int) $this->user()['id'], 'roles' => Permissions::roles(), 'modules' => $cfg['modules'], 'actionLabels' => $cfg['actions'],
            'overrides' => $overrides, 'matrix' => $matrix, 'errors' => $errors]);
        $r->status = $status;
        return $r;
    }

    public function update(string $id): Response
    {
        $u = $this->target($id);
        $self = (int) $u['id'] === (int) $this->user()['id'];
        $name = mb_substr(trim($this->req->str('full_name')), 0, 120);
        $username = strtolower(trim($this->req->str('username')));
        $role = $self ? (string) $u['role'] : $this->req->str('role');   // peran akun sendiri tidak dapat diubah di sini
        $pw = (string) ($this->req->post['password'] ?? '');
        $e = [];
        if ($name === '') {
            $e['full_name'] = 'Nama lengkap wajib diisi.';
        }
        if (!preg_match('/^[a-z0-9._-]{3,50}$/', $username)) {
            $e['username'] = 'Username 3–50 karakter (huruf kecil, angka, titik, garis bawah, strip).';
        } elseif ($username !== $u['username'] && Db::val('SELECT id FROM users WHERE username = ? AND id <> ?', [$username, (int) $u['id']])) {
            $e['username'] = 'Username sudah dipakai.';
        }
        if (!Permissions::isRole($role)) {
            $e['role'] = 'Peran tidak valid.';
        } elseif ($u['role'] === 'super_admin' && $role !== 'super_admin' && $this->activeAdmins((int) $u['id']) < 1) {
            $e['role'] = 'Harus tersisa minimal satu Super Admin aktif.';
        }
        if ($pw !== '' && (strlen($pw) < 10 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw))) {
            $e['password'] = 'Password baru minimal 10 karakter dan mengandung huruf dan angka (kosongkan bila tidak diubah).';
        }
        // penyesuaian hak akses: hanya bila dicentang & peran bukan Super Admin; yang disimpan hanya baris yang BERBEDA dari bawaan peran
        $new = Permissions::isRole($role) ? $this->postedOverrides($role) : [];
        if ($e) {
            return $this->accessView(array_replace($u, ['full_name' => $name, 'username' => $username, 'role' => Permissions::isRole($role) ? $role : $u['role']]), $new, $e, 422);
        }
        $old = Permissions::overrides((int) $u['id']);
        Db::tx(function () use ($u, $name, $username, $role, $pw, $new, $old) {
            $upd = ['full_name' => $name, 'username' => $username, 'role' => $role];
            if ($pw !== '') {
                $upd['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
                $upd['must_change_password'] = 0;
            }
            Db::update('users', (int) $u['id'], $upd);
            Db::q('DELETE FROM user_permissions WHERE user_id = ?', [(int) $u['id']]);
            foreach ($new as $k => $effect) {
                Db::insert('user_permissions', ['user_id' => (int) $u['id'], 'perm_key' => $k, 'effect' => $effect]);
            }
            Audit::log('user_update', 'user', (string) $u['id'], "Ubah pengguna {$u['username']}" . ($pw !== '' ? ' (password diganti)' : '') . ($old !== $new ? ' · hak akses disesuaikan: ' . ($new ? count($new) . ' penyesuaian' : 'kembali ke bawaan peran') : ''),
                ['full_name' => $u['full_name'], 'username' => $u['username'], 'role' => $u['role'], 'permissions' => $old],
                ['full_name' => $name, 'username' => $username, 'role' => $role, 'permissions' => $new]);
            if ($username !== $u['username']) {
                Db::q('DELETE FROM login_attempts WHERE username = ?', [$u['username']]);
            }
        });
        Permissions::forget((int) $u['id']);
        $this->flash('success', 'Pengguna diperbarui (berlaku pada permintaan berikutnya).');
        return $this->redirect('/users');
    }

    /** Penyesuaian dari kiriman formulir: hanya bila "Sesuaikan akses" dicentang & peran bukan Super Admin; yang dikembalikan hanya yang BERBEDA dari bawaan peran. */
    private function postedOverrides(string $role): array
    {
        $out = [];
        if ($role !== 'super_admin' && $this->req->str('customize_permissions') === '1') {
            $posted = (array) ($this->req->post['uperm'] ?? []);
            foreach (Permissions::keys() as $k) {
                $want = isset($posted[$k]) && (string) $posted[$k] === '1';
                if ($want !== Permissions::roleAllows($role, $k)) {
                    $out[$k] = $want ? 'allow' : 'deny';
                }
            }
        }
        return $out;
    }

    public function setRole(string $id): Response
    {
        $u = $this->target($id);
        $role = $this->req->str('role');
        if (!Permissions::isRole($role)) {
            $this->flash('error', 'Peran tidak valid.');
            return $this->redirect('/users');
        }
        if ((int) $u['id'] === (int) $this->user()['id']) {
            $this->flash('error', 'Anda tidak dapat mengubah peran akun Anda sendiri.');
            return $this->redirect('/users');
        }
        if ($u['role'] === 'super_admin' && $role !== 'super_admin' && $this->activeAdmins((int) $u['id']) < 1) {
            $this->flash('error', 'Harus tersisa minimal satu Super Admin aktif.');
            return $this->redirect('/users');
        }
        Db::tx(function () use ($u, $role) {
            Db::update('users', (int) $u['id'], ['role' => $role]);
            Audit::log('user_role', 'user', (string) $u['id'], "Ubah peran {$u['username']}: {$u['role']} → $role", ['role' => $u['role']], ['role' => $role]);
        });
        $this->flash('success', 'Peran diperbarui (berlaku pada permintaan berikutnya).');
        return $this->redirect('/users');
    }

    public function setStatus(string $id): Response
    {
        $u = $this->target($id);
        $status = $this->req->str('status') === 'disabled' ? 'disabled' : 'active';
        if ((int) $u['id'] === (int) $this->user()['id']) {
            $this->flash('error', 'Anda tidak dapat menonaktifkan akun Anda sendiri.');
            return $this->redirect('/users');
        }
        if ($status === 'disabled' && $u['role'] === 'super_admin' && $this->activeAdmins((int) $u['id']) < 1) {
            $this->flash('error', 'Harus tersisa minimal satu Super Admin aktif.');
            return $this->redirect('/users');
        }
        Db::tx(function () use ($u, $status) {
            Db::update('users', (int) $u['id'], ['status' => $status]);
            Audit::log('user_status', 'user', (string) $u['id'], "Akun {$u['username']} → $status", ['status' => $u['status']], ['status' => $status]);
        });
        $this->flash('success', $status === 'active' ? 'Akun diaktifkan.' : 'Akun dinonaktifkan; sesi aktifnya otomatis berakhir.');
        return $this->redirect('/users');
    }

    public function resetPassword(string $id): Response
    {
        $u = $this->target($id);
        $pw = $this->tempPassword((string) $u['username']);
        Db::tx(function () use ($u, $pw) {
            Db::update('users', (int) $u['id'], ['password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'must_change_password' => 0]);
            Db::q('DELETE FROM login_attempts WHERE username = ?', [$u['username']]);
            Audit::log('user_password_reset', 'user', (string) $u['id'], "Atur ulang password {$u['username']}");
        });
        $_SESSION['new_credentials'] = ['username' => $u['username'], 'password' => $pw];
        return $this->redirect('/users');
    }
}
