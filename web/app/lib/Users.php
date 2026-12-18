<?php
declare(strict_types=1);

namespace PG;

/** Alta, edición y estados de usuarios (Administración) + autoregistro. */
final class Users
{
    public const ROLES = ['admin' => 'Administración', 'cafe' => 'Cafetería', 'user' => 'Cliente'];

    public static function view(array $u): array
    {
        $now = Clock::now();
        return [
            'id'                 => (int)$u['id'],
            'role'               => $u['role'],
            'status'             => $u['status'],
            'username'           => $u['username'],
            'email'              => $u['email'],
            'full_name'          => $u['full_name'],
            'group_name'         => $u['group_name'],
            'daily_limit'        => $u['daily_limit'] === null ? null : (int)$u['daily_limit'],
            'must_change_secret' => (bool)$u['must_change_secret'],
            'locked'             => $u['locked_until'] !== null && $u['locked_until'] > $now,
            'locked_until'       => $u['locked_until'],
            'failed_attempts'    => (int)$u['failed_attempts'],
            'created_at'         => $u['created_at'],
            'last_login_at'      => $u['last_login_at'],
            'balance'            => isset($u['balance']) ? (int)$u['balance'] : null,
            'held'               => isset($u['held']) ? (int)$u['held'] : null,
        ];
    }

    public static function get(int $id): array
    {
        $u = DB::one('SELECT u.*, a.balance, a.held FROM users u LEFT JOIN accounts a ON a.user_id = u.id WHERE u.id = ?', [$id]);
        if (!$u) {
            throw new ApiError(404, 'Usuario no encontrado.', 'not_found');
        }
        return $u;
    }

    public static function search(array $q): array
    {
        $where = [];
        $p = [];
        if (!empty($q['q']) && is_string($q['q'])) {
            $where[] = '(u.full_name LIKE :q OR u.username LIKE :q OR u.email LIKE :q OR u.group_name LIKE :q)';
            $p['q'] = '%' . str_replace(['%', '_'], ['\%', '\_'], mb_substr($q['q'], 0, 60)) . '%';
        }
        if (!empty($q['role']) && isset(self::ROLES[$q['role']])) {
            $where[] = 'u.role = :role';
            $p['role'] = $q['role'];
        }
        if (!empty($q['status']) && in_array($q['status'], ['pending', 'active', 'disabled'], true)) {
            $where[] = 'u.status = :status';
            $p['status'] = $q['status'];
        }
        if (!empty($q['locked'])) {
            $where[] = 'u.locked_until > :now';
            $p['now'] = Clock::now();
        }
        $sql = 'SELECT u.*, a.balance, a.held FROM users u LEFT JOIN accounts a ON a.user_id = u.id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . " ORDER BY CASE u.status WHEN 'pending' THEN 0 ELSE 1 END, u.full_name COLLATE NOCASE LIMIT 500";
        $sql = str_replace('LIKE :q', "LIKE :q ESCAPE '\\'", $sql);
        return array_map([self::class, 'view'], DB::all($sql, $p));
    }

    private static function assertUnique(string $username, ?string $email, ?int $exceptId = null): void
    {
        $u = DB::one('SELECT id FROM users WHERE username = ? AND id <> ?', [$username, $exceptId ?? 0]);
        if ($u) {
            throw new ApiError(409, 'Ese nombre de usuario ya existe.', 'duplicate', ['field' => 'username']);
        }
        if ($email !== null) {
            $u = DB::one('SELECT id FROM users WHERE (email = ? OR username = ?) AND id <> ?', [$email, $email, $exceptId ?? 0]);
            if ($u) {
                throw new ApiError(409, 'Ese correo ya está registrado.', 'duplicate', ['field' => 'email']);
            }
        }
    }

    /**
     * Alta por Administración. Si no se da PIN/contraseña se genera uno y se
     * devuelve UNA sola vez; el usuario tendrá que cambiarlo al entrar.
     */
    public static function create(array $in, ?int $adminId): array
    {
        $role = (string)($in['role'] ?? 'user');
        if (!isset(self::ROLES[$role])) {
            throw new ApiError(422, 'Rol no válido.', 'validation', ['field' => 'role']);
        }
        $username = V::username($in);
        $email = V::email($in);
        $name = V::str($in, 'full_name', 2, 80, 'El nombre');
        $group = V::str($in, 'group_name', 1, 40, 'El grupo', false);
        $limit = $role === 'user'
            ? (array_key_exists('daily_limit', $in) ? V::optInt($in, 'daily_limit', 0, 10000, 'El límite diario') : self::defaultLimit())
            : null;
        $secret = (string)($in['secret'] ?? '');
        $generated = false;
        if ($secret === '') {
            $secret = $role === 'user' ? Secret::randomPin() : Secret::randomPassword();
            $generated = true;
        }
        Secret::checkFormat($role, $secret);
        $mustChange = $generated || !empty($in['must_change']) ? 1 : 0;

        $id = DB::tx(function () use ($role, $username, $email, $name, $group, $limit, $secret, $mustChange, $adminId): int {
            self::assertUnique($username, $email);
            $now = Clock::now();
            $id = DB::insert(
                'INSERT INTO users (role, status, username, email, full_name, group_name, secret_hash, must_change_secret, daily_limit, created_at, updated_at)
                 VALUES (?, \'active\', ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$role, $username, $email, $name, $group, Secret::hash($secret), $mustChange, $limit, $now, $now]
            );
            if ($role === 'user') {
                DB::run('INSERT INTO accounts (user_id, updated_at) VALUES (?, ?)', [$id, $now]);
            }
            Audit::log('user_created', [
                'actor' => $adminId, 'subject' => $id,
                'details' => ['rol' => $role, 'usuario' => $username, 'nombre' => $name, 'grupo' => $group, 'limite_diario' => $limit],
            ]);
            return $id;
        });
        return ['user' => self::view(self::get($id)), 'secret' => $generated ? $secret : null];
    }

    public static function defaultLimit(): ?int
    {
        $d = Config::get('DEFAULT_DAILY_LIMIT_G');
        return ($d === '' || $d === null || (int)$d <= 0) ? null : (int)$d;
    }

    /** Autoregistro desde el QR: queda «pendiente» hasta que Jefatura lo activa. */
    public static function register(array $in): array
    {
        if (!Config::bool('ALLOW_SELF_REGISTER')) {
            throw new ApiError(403, 'El registro está cerrado. Pide tu cuenta en Jefatura de Estudios.', 'register_closed');
        }
        // Antispam: campo trampa invisible y tiempo mínimo de relleno.
        if (!empty($in['website'])) {
            throw new ApiError(422, 'No se ha podido completar el registro.', 'spam');
        }
        $elapsed = (int)($in['elapsed_ms'] ?? 0);
        if ($elapsed < 2500) {
            throw new ApiError(422, 'Revisa los datos y vuelve a enviar el formulario.', 'too_fast');
        }
        $ip = Http::ip();
        $recent = (int)DB::val("SELECT COUNT(*) FROM audit_log WHERE event = 'user_registered' AND ip = ? AND created_at >= ?", [$ip, Clock::now(-3600)]);
        if ($recent >= Config::int('REGISTER_MAX_PER_IP_H')) {
            throw new ApiError(429, 'Se han hecho demasiados registros desde esta conexión. Inténtalo más tarde.', 'throttled');
        }
        if (empty($in['accept'])) {
            throw new ApiError(422, 'Tienes que aceptar las condiciones de uso y la política de privacidad.', 'validation', ['field' => 'accept']);
        }
        $username = V::username($in);
        $email = V::email($in, 'email', true);
        $name = V::str($in, 'full_name', 5, 80, 'El nombre y apellidos');
        $group = V::str($in, 'group_name', 1, 40, 'El curso o grupo', false);
        $pin = (string)($in['pin'] ?? '');
        Secret::checkFormat('user', $pin);

        $id = DB::tx(function () use ($username, $email, $name, $group, $pin): int {
            self::assertUnique($username, $email);
            $now = Clock::now();
            $id = DB::insert(
                "INSERT INTO users (role, status, username, email, full_name, group_name, secret_hash, daily_limit, created_at, updated_at)
                 VALUES ('user', 'pending', ?, ?, ?, ?, ?, ?, ?, ?)",
                [$username, $email, $name, $group, Secret::hash($pin), self::defaultLimit(), $now, $now]
            );
            DB::run('INSERT INTO accounts (user_id, updated_at) VALUES (?, ?)', [$id, $now]);
            Audit::log('user_registered', ['actor' => $id, 'subject' => $id, 'details' => ['usuario' => $username, 'grupo' => $group]]);
            return $id;
        });
        return ['id' => $id, 'status' => 'pending'];
    }

    /** Edición por Administración (cada cambio queda con su antes/después). */
    public static function update(int $id, array $in, int $adminId): array
    {
        $u = self::get($id);
        $changes = [];
        $set = [];
        $p = [];
        if (array_key_exists('full_name', $in)) {
            $v = V::str($in, 'full_name', 2, 80, 'El nombre');
            if ($v !== $u['full_name']) { $set[] = 'full_name = :full_name'; $p['full_name'] = $v; $changes['nombre'] = [$u['full_name'], $v]; }
        }
        if (array_key_exists('username', $in)) {
            $v = V::username($in);
            if ($v !== $u['username']) { $set[] = 'username = :username'; $p['username'] = $v; $changes['usuario'] = [$u['username'], $v]; }
        }
        if (array_key_exists('email', $in)) {
            $v = V::email($in);
            if ($v !== $u['email']) { $set[] = 'email = :email'; $p['email'] = $v; $changes['correo'] = [$u['email'], $v]; }
        }
        if (array_key_exists('group_name', $in)) {
            $v = V::str($in, 'group_name', 1, 40, 'El grupo', false);
            if ($v !== $u['group_name']) { $set[] = 'group_name = :group_name'; $p['group_name'] = $v; $changes['grupo'] = [$u['group_name'], $v]; }
        }
        if (array_key_exists('daily_limit', $in) && $u['role'] === 'user') {
            $v = V::optInt($in, 'daily_limit', 0, 10000, 'El límite diario');
            $old = $u['daily_limit'] === null ? null : (int)$u['daily_limit'];
            if ($v !== $old) { $set[] = 'daily_limit = :daily_limit'; $p['daily_limit'] = $v; $changes['limite_diario'] = [$old, $v]; }
        }
        if (array_key_exists('status', $in)) {
            $v = (string)$in['status'];
            if (!in_array($v, ['pending', 'active', 'disabled'], true)) {
                throw new ApiError(422, 'Estado no válido.', 'validation', ['field' => 'status']);
            }
            if ($v !== $u['status']) {
                if ($id === $adminId) {
                    throw new ApiError(422, 'No puedes cambiar el estado de tu propia cuenta.', 'self');
                }
                $set[] = 'status = :status'; $p['status'] = $v; $changes['estado'] = [$u['status'], $v];
            }
        }
        if (array_key_exists('role', $in) && $in['role'] !== $u['role']) {
            throw new ApiError(422, 'El rol no se puede cambiar: crea una cuenta nueva con el rol adecuado.', 'validation', ['field' => 'role']);
        }
        if (!$set) {
            return self::view($u);
        }
        DB::tx(function () use ($id, $set, $p, $changes, $adminId, $u): void {
            self::assertUnique($p['username'] ?? $u['username'], array_key_exists('email', $p) ? $p['email'] : null, $id);
            if (($p['status'] ?? null) !== null && $u['role'] === 'admin' && $p['status'] !== 'active') {
                $admins = (int)DB::val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND id <> ?", [$id]);
                if ($admins === 0) {
                    throw new ApiError(422, 'Debe quedar al menos una cuenta de Administración activa.', 'last_admin');
                }
            }
            $p['id'] = $id;
            $p['now'] = Clock::now();
            DB::run('UPDATE users SET ' . implode(', ', $set) . ', updated_at = :now WHERE id = :id', $p);
            if (isset($p['status']) && $p['status'] !== 'active') {
                Auth::revokeAll($id);
                // Libera cualquier pago pendiente del usuario desactivado.
                foreach (DB::all("SELECT * FROM payment_requests WHERE user_id = ? AND status = 'pending'", [$id]) as $r) {
                    DB::run("UPDATE payment_requests SET status = 'cancelled', resolved_at = ?, resolved_by = ?, reject_reason = 'Cuenta desactivada' WHERE id = ?", [Clock::now(), $adminId, $r['id']]);
                    DB::run('UPDATE accounts SET held = MAX(held - ?, 0) WHERE user_id = ?', [$r['amount'], $id]);
                    Audit::log('payment_cancelled', ['actor' => $adminId, 'subject' => $id, 'amount' => (int)$r['amount'], 'ref_type' => 'payment_request', 'ref_id' => (int)$r['id'], 'details' => ['motivo' => 'Cuenta desactivada']]);
                }
            }
            $event = isset($changes['limite_diario']) && count($changes) === 1 ? 'limit_changed' : 'user_updated';
            if (isset($changes['estado']) && $changes['estado'][0] === 'pending' && $changes['estado'][1] === 'active') {
                $event = count($changes) === 1 ? 'user_activated' : 'user_updated';
            }
            Audit::log($event, ['actor' => $adminId, 'subject' => $id, 'details' => ['cambios' => $changes]]);
        });
        return self::view(self::get($id));
    }

    /** Reinicio de PIN/contraseña por Administración: se devuelve una sola vez. */
    public static function resetSecret(int $id, int $adminId, ?string $secret = null): array
    {
        $u = self::get($id);
        $generated = $secret === null || $secret === '';
        if ($generated) {
            $secret = $u['role'] === 'user' ? Secret::randomPin() : Secret::randomPassword();
        }
        Secret::checkFormat($u['role'], $secret);
        DB::tx(function () use ($id, $adminId, $secret, $u): void {
            DB::run(
                'UPDATE users SET secret_hash = ?, must_change_secret = 1, failed_attempts = 0, first_failed_at = NULL, locked_until = NULL, updated_at = ? WHERE id = ?',
                [Secret::hash($secret), Clock::now(), $id]
            );
            Auth::revokeAll($id);
            Audit::log('secret_reset', ['actor' => $adminId, 'subject' => $id, 'details' => ['tipo' => $u['role'] === 'user' ? 'PIN' : 'contraseña']]);
        });
        return ['user' => self::view(self::get($id)), 'secret' => $secret];
    }

    public static function unlock(int $id, int $adminId): array
    {
        DB::tx(function () use ($id, $adminId): void {
            self::get($id);
            DB::run('UPDATE users SET failed_attempts = 0, first_failed_at = NULL, locked_until = NULL, updated_at = ? WHERE id = ?', [Clock::now(), $id]);
            Audit::log('account_unlocked', ['actor' => $adminId, 'subject' => $id]);
        });
        return self::view(self::get($id));
    }

    /** Cambio del propio PIN/contraseña (obligatorio tras un reinicio). */
    public static function changeOwnSecret(array $s, string $current, string $new): void
    {
        $u = self::get((int)$s['id']);
        if (!Secret::verify($current, (string)$u['secret_hash'])) {
            throw new ApiError(422, $u['role'] === 'user' ? 'El PIN actual no es correcto.' : 'La contraseña actual no es correcta.', 'bad_current', ['field' => 'current']);
        }
        Secret::checkFormat($u['role'], $new);
        if ($new === $current) {
            throw new ApiError(422, 'El nuevo tiene que ser distinto del actual.', 'validation', ['field' => 'new']);
        }
        DB::tx(function () use ($u, $new, $s): void {
            DB::run('UPDATE users SET secret_hash = ?, must_change_secret = 0, updated_at = ? WHERE id = ?', [Secret::hash($new), Clock::now(), $u['id']]);
            // Cierra el resto de sesiones abiertas del usuario.
            DB::run('UPDATE sessions SET revoked = 1 WHERE user_id = ? AND id <> ?', [$u['id'], $s['sid']]);
            Audit::log('secret_changed', ['actor' => (int)$u['id'], 'subject' => (int)$u['id']]);
        });
    }
}

/** Tareas automáticas sin cron: copia diaria y contador de visitas. */
final class Maintenance
{
    /** Copia diaria consistente (VACUUM INTO) en <datos>/copias, la primera petición de cada día. */
    public static function dailyBackup(): void
    {
        $today = Clock::today();
        if (DB::meta('last_backup_day') === $today) {
            return;
        }
        $n = DB::run("INSERT INTO meta (k, v) VALUES ('last_backup_day', :d) ON CONFLICT(k) DO UPDATE SET v = :d WHERE v <> :d", ['d' => $today]);
        if ($n !== 1) {
            return; // otra petición se adelantó
        }
        $dir = Config::dataDir() . '/copias';
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $file = "$dir/pagos-$today.sqlite";
        if (!is_file($file)) {
            try {
                DB::pdo()->exec('VACUUM INTO ' . DB::pdo()->quote($file));
                @chmod($file, 0640);
            } catch (\Throwable $e) {
                error_log('[pagospanateca] copia diaria fallida: ' . $e->getMessage());
            }
        }
        $keep = max(3, Config::int('BACKUP_KEEP_DAYS'));
        $files = glob("$dir/pagos-*.sqlite") ?: [];
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - $keep)) as $old) {
            @unlink($old);
        }
    }

    public static function countVisit(): void
    {
        DB::run('INSERT INTO visits (day, count) VALUES (?, 1) ON CONFLICT(day) DO UPDATE SET count = count + 1', [Clock::today()]);
    }

    public static function totalVisits(): int
    {
        return (int)DB::val('SELECT COALESCE(SUM(count), 0) FROM visits');
    }
}
