<?php
declare(strict_types=1);

namespace PG;

/**
 * Registro de auditoría inmutable y encadenado (SHA-256).
 * Cada fila incluye el hash de la anterior: si alguien altera o borra
 * una fila directamente en la base, Audit::verify() lo detecta.
 */
final class Audit
{
    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /** Texto canónico de una fila (el mismo al escribir y al verificar). */
    private static function canonical(array $r): string
    {
        $parts = [];
        foreach (['created_at', 'event', 'actor_id', 'subject_user_id', 'amount', 'ref_type', 'ref_id', 'ip', 'details'] as $k) {
            $parts[] = (string)($r[$k] ?? '');
        }
        return implode("\x1f", $parts);
    }

    public static function log(string $event, array $o = []): int
    {
        return DB::tx(function () use ($event, $o): int {
            $prev = DB::meta('audit_head') ?? self::GENESIS;
            $row = [
                'created_at'      => Clock::now(),
                'event'           => $event,
                'actor_id'        => $o['actor'] ?? null,
                'subject_user_id' => $o['subject'] ?? null,
                'amount'          => $o['amount'] ?? null,
                'ref_type'        => $o['ref_type'] ?? null,
                'ref_id'          => $o['ref_id'] ?? null,
                'ip'              => $o['ip'] ?? (PHP_SAPI === 'cli' ? 'cli' : Http::ip()),
                'details'         => isset($o['details']) ? json_encode($o['details'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            ];
            $hash = hash('sha256', $prev . "\x1e" . self::canonical($row));
            $id = DB::insert(
                'INSERT INTO audit_log (created_at, event, actor_id, subject_user_id, amount, ref_type, ref_id, ip, details, prev_hash, hash)
                 VALUES (:created_at, :event, :actor_id, :subject_user_id, :amount, :ref_type, :ref_id, :ip, :details, :prev, :hash)',
                $row + ['prev' => $prev, 'hash' => $hash]
            );
            DB::setMeta('audit_head', $hash);
            return $id;
        });
    }

    /** Recorre toda la cadena. Devuelve ['ok'=>bool, 'rows'=>n, 'broken_at'=>id|null]. */
    public static function verify(): array
    {
        $prev = self::GENESIS;
        $n = 0;
        $st = DB::pdo()->query('SELECT * FROM audit_log ORDER BY id');
        while ($r = $st->fetch()) {
            $n++;
            $expected = hash('sha256', $prev . "\x1e" . self::canonical($r));
            if ($r['prev_hash'] !== $prev || !hash_equals($expected, (string)$r['hash'])) {
                return ['ok' => false, 'rows' => $n, 'broken_at' => (int)$r['id']];
            }
            $prev = $r['hash'];
        }
        $head = DB::meta('audit_head');
        if ($n > 0 && $head !== $prev) {
            return ['ok' => false, 'rows' => $n, 'broken_at' => 'cabeza'];
        }
        return ['ok' => true, 'rows' => $n, 'broken_at' => null];
    }
}

/**
 * PIN y contraseñas: Argon2id sobre HMAC-SHA256 con una «pimienta»
 * guardada en config.ini (fuera de la base). Con 10 000 PIN posibles,
 * sin la pimienta una copia robada de la base no sirve para averiguarlos.
 */
final class Secret
{
    private static function pepper(): string
    {
        $p = (string)Config::get('PIN_PEPPER');
        if (strlen($p) < 32) {
            throw new ApiError(500, 'Falta PIN_PEPPER en la configuración.', 'config');
        }
        return $p;
    }

    private static function algo(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    public static function hash(string $secret): string
    {
        return password_hash(hash_hmac('sha256', $secret, self::pepper()), self::algo());
    }

    public static function verify(string $secret, string $hash): bool
    {
        return password_verify(hash_hmac('sha256', $secret, self::pepper()), $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algo());
    }

    /** Hash de relleno para que «usuario inexistente» tarde lo mismo. */
    public static function dummyVerify(string $secret): void
    {
        static $dummy = null;
        $dummy ??= self::hash('no-existe-' . bin2hex(random_bytes(4)));
        password_verify(hash_hmac('sha256', $secret, self::pepper()), $dummy);
    }

    public static function validPin(string $pin): bool
    {
        return (bool)preg_match('/^\d{4}$/', $pin);
    }

    /** PIN demasiado fáciles: 0000, 1111, 1234, 4321, 2580... */
    public static function weakPin(string $pin): bool
    {
        if (preg_match('/^(\d)\1{3}$/', $pin)) {
            return true;
        }
        $up = '01234567890';
        $down = '09876543210';
        return str_contains($up, $pin) || str_contains($down, $pin) || in_array($pin, ['2580', '0852', '1212', '6969', '1122', '1004'], true);
    }

    public static function randomPin(): string
    {
        do {
            $p = str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } while (self::weakPin($p));
        return $p;
    }

    public static function randomPassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $s = '';
        for ($i = 0; $i < 14; $i++) {
            $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return substr($s, 0, 5) . '-' . substr($s, 5, 4) . '-' . substr($s, 9);
    }

    /** Comprueba el formato según el rol: PIN de 4 cifras o contraseña. */
    public static function checkFormat(string $role, string $secret): void
    {
        if ($role === 'user') {
            if (!self::validPin($secret)) {
                throw new ApiError(422, 'El PIN debe tener exactamente 4 cifras.', 'validation', ['field' => 'pin']);
            }
            if (self::weakPin($secret)) {
                throw new ApiError(422, 'Ese PIN es demasiado fácil de adivinar (repetido o seguido). Elige otro.', 'validation', ['field' => 'pin']);
            }
        } elseif (mb_strlen($secret) < 10 || mb_strlen($secret) > 128) {
            throw new ApiError(422, 'La contraseña debe tener al menos 10 caracteres.', 'validation', ['field' => 'password']);
        }
    }
}

/** Sesiones, inicio de sesión, bloqueo y CSRF. */
final class Auth
{
    public const COOKIE = 'pg_sesion';
    private static ?array $current = null;

    private static function ttlSeconds(string $role): int
    {
        return match ($role) {
            'admin' => Config::int('SESSION_HOURS_ADMIN') * 3600,
            'cafe'  => Config::int('SESSION_HOURS_CAFE') * 3600,
            default => Config::int('SESSION_DAYS_USER') * 86400,
        };
    }

    private static function setCookie(string $value, int $expires): void
    {
        setcookie(self::COOKIE, $value, [
            'expires'  => $expires,
            'path'     => Http::basePath(),
            'secure'   => Config::bool('COOKIE_SECURE'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** Inicio de sesión con usuario/correo + PIN (o contraseña para personal). */
    public static function login(string $login, string $secret): array
    {
        $ip = Http::ip();
        $now = Clock::now();
        $login = strtolower(trim($login));

        // 1) Límite por conexión: frena a quien prueba PIN contra muchas cuentas.
        $ipFails = (int)DB::val(
            'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND success = 0 AND created_at >= ?',
            [$ip, Clock::now(-60 * Config::int('IP_WINDOW_MIN'))]
        );
        if ($ipFails >= Config::int('IP_MAX_FAILS')) {
            throw new ApiError(429, 'Demasiados intentos fallidos desde esta conexión. Espera unos minutos.', 'ip_throttled');
        }

        $u = DB::one('SELECT * FROM users WHERE username = ? OR email = ?', [$login, $login]);
        if (!$u) {
            Secret::dummyVerify($secret);
            DB::insert('INSERT INTO login_attempts (user_id, login, ip, success, created_at) VALUES (NULL, ?, ?, 0, ?)', [mb_substr($login, 0, 120), $ip, $now]);
            throw new ApiError(401, 'Usuario o PIN incorrectos.', 'bad_credentials');
        }

        // 2) Cuenta bloqueada temporalmente.
        if ($u['locked_until'] !== null && $u['locked_until'] > $now) {
            DB::insert('INSERT INTO login_attempts (user_id, login, ip, success, created_at) VALUES (?, ?, ?, 0, ?)', [$u['id'], $login, $ip, $now]);
            throw new ApiError(423, 'Cuenta bloqueada temporalmente por intentos fallidos. Podrás volver a intentarlo a las '
                . Clock::local($u['locked_until'], 'H:i') . ' o pedir el desbloqueo en Jefatura.', 'locked', ['until' => $u['locked_until']]);
        }

        if (!Secret::verify($secret, (string)$u['secret_hash'])) {
            $locked = DB::tx(function () use ($u, $login, $ip, $now): bool {
                DB::insert('INSERT INTO login_attempts (user_id, login, ip, success, created_at) VALUES (?, ?, ?, 0, ?)', [$u['id'], $login, $ip, $now]);
                $fresh = DB::one('SELECT failed_attempts, first_failed_at FROM users WHERE id = ?', [$u['id']]);
                $windowStart = Clock::now(-60 * Config::int('LOGIN_WINDOW_MIN'));
                if ($fresh['first_failed_at'] === null || $fresh['first_failed_at'] < $windowStart) {
                    $fails = 1;
                    $first = $now;
                } else {
                    $fails = (int)$fresh['failed_attempts'] + 1;
                    $first = $fresh['first_failed_at'];
                }
                if ($fails >= Config::int('LOGIN_MAX_FAILS')) {
                    $until = Clock::now(60 * Config::int('LOCK_MIN'));
                    // Solo se bloquean nuevos accesos: las sesiones ya abiertas del
                    // dueño siguen vivas (si no, cualquiera podría echarle a propósito).
                    DB::run('UPDATE users SET failed_attempts = 0, first_failed_at = NULL, locked_until = ? WHERE id = ?', [$until, $u['id']]);
                    Audit::log('account_locked', ['subject' => (int)$u['id'], 'details' => ['fallos' => $fails, 'hasta' => $until]]);
                    return true;
                }
                DB::run('UPDATE users SET failed_attempts = ?, first_failed_at = ? WHERE id = ?', [$fails, $first, $u['id']]);
                return false;
            });
            if ($locked) {
                throw new ApiError(423, 'Has fallado ' . Config::int('LOGIN_MAX_FAILS') . ' veces en una hora: la cuenta queda bloqueada durante '
                    . Config::int('LOCK_MIN') . ' minutos. Si lo necesitas antes, pide el desbloqueo en Jefatura.', 'locked');
            }
            throw new ApiError(401, $u['role'] === 'user' ? 'Usuario o PIN incorrectos.' : 'Usuario o contraseña incorrectos.', 'bad_credentials');
        }

        if ($u['status'] === 'pending') {
            throw new ApiError(403, 'Tu cuenta está pendiente de activación. Pasa por Jefatura de Estudios para activarla y recargar tus primeros Gallarditos.', 'pending');
        }
        if ($u['status'] !== 'active') {
            throw new ApiError(403, 'Esta cuenta está desactivada. Consulta en Jefatura de Estudios.', 'disabled');
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $csrf = bin2hex(random_bytes(24));
        $ttl = self::ttlSeconds($u['role']);
        DB::tx(function () use ($u, $token, $csrf, $ttl, $ip, $now, $secret): void {
            DB::insert('INSERT INTO login_attempts (user_id, login, ip, success, created_at) VALUES (?, ?, ?, 1, ?)', [$u['id'], $u['username'], $ip, $now]);
            $set = 'failed_attempts = 0, first_failed_at = NULL, locked_until = NULL, last_login_at = :now';
            $p = ['now' => $now, 'id' => $u['id']];
            if (Secret::needsRehash((string)$u['secret_hash'])) {
                $set .= ', secret_hash = :h';
                $p['h'] = Secret::hash($secret);
            }
            DB::run("UPDATE users SET $set WHERE id = :id", $p);
            DB::insert(
                'INSERT INTO sessions (token_hash, user_id, csrf, created_at, expires_at, last_seen_at, ip, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [hash('sha256', $token), $u['id'], $csrf, $now, Clock::now($ttl), $now, $ip, mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)]
            );
            Audit::log('login', ['actor' => (int)$u['id'], 'subject' => (int)$u['id']]);
            // Limpieza ocasional de sesiones caducadas y de intentos antiguos.
            if (random_int(1, 20) === 1) {
                DB::run('DELETE FROM sessions WHERE expires_at < ? OR revoked = 1', [Clock::now(-86400)]);
                DB::run('DELETE FROM login_attempts WHERE created_at < ?', [Clock::now(-90 * 86400)]);
            }
        });
        self::setCookie($token, time() + $ttl);
        self::$current = null;
        return ['user' => self::publicUser(self::reloadUser((int)$u['id'])), 'csrf' => $csrf];
    }

    private static function reloadUser(int $id): array
    {
        return DB::one('SELECT * FROM users WHERE id = ?', [$id]) ?? throw new ApiError(404, 'Usuario no encontrado.');
    }

    /** Sesión actual (o null). Valida caducidad, inactividad y estado. */
    public static function current(): ?array
    {
        if (self::$current !== null) {
            return self::$current;
        }
        $token = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($token) || strlen($token) < 30 || strlen($token) > 64) {
            return null;
        }
        $s = DB::one(
            'SELECT s.id AS sid, s.csrf, s.expires_at, s.last_seen_at, s.revoked, u.*
               FROM sessions s JOIN users u ON u.id = s.user_id
              WHERE s.token_hash = ?',
            [hash('sha256', $token)]
        );
        $now = Clock::now();
        if (!$s || $s['revoked'] || $s['expires_at'] <= $now || $s['status'] !== 'active') {
            return null;
        }
        if ($s['role'] === 'admin' && $s['last_seen_at'] < Clock::now(-60 * Config::int('ADMIN_IDLE_MIN'))) {
            DB::run('UPDATE sessions SET revoked = 1 WHERE id = ?', [$s['sid']]);
            return null;
        }
        // Actualiza «visto por última vez» como mucho una vez por minuto.
        if ($s['last_seen_at'] < Clock::now(-60)) {
            $p = [$now, $s['sid']];
            $sql = 'UPDATE sessions SET last_seen_at = ? WHERE id = ?';
            if ($s['role'] === 'user') {
                // Sesión deslizante para clientes: el QR les deja entrar sin volver a teclear.
                $ttl = self::ttlSeconds('user');
                $sql = 'UPDATE sessions SET last_seen_at = ?, expires_at = ? WHERE id = ?';
                $p = [$now, Clock::now($ttl), $s['sid']];
                self::setCookie($token, time() + $ttl);
            }
            DB::run($sql, $p);
        }
        return self::$current = $s;
    }

    /** Exige sesión con uno de los roles dados; en escrituras exige el token CSRF. */
    public static function require(string ...$roles): array
    {
        $s = self::current();
        if (!$s) {
            throw new ApiError(401, 'Tu sesión ha caducado. Vuelve a entrar.', 'no_session');
        }
        if ($roles && !in_array($s['role'], $roles, true)) {
            throw new ApiError(403, 'No tienes permiso para esta acción.', 'forbidden');
        }
        if (Http::method() !== 'GET') {
            $sent = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
            if ($sent === '' || !hash_equals((string)$s['csrf'], $sent)) {
                throw new ApiError(403, 'La página ha caducado. Recárgala e inténtalo de nuevo.', 'csrf');
            }
        }
        if ((int)$s['must_change_secret'] === 1 && !self::$allowMustChange) {
            throw new ApiError(403, 'Antes de seguir tienes que cambiar tu PIN o contraseña.', 'must_change_secret');
        }
        return $s;
    }

    private static bool $allowMustChange = false;

    public static function allowMustChange(): void
    {
        self::$allowMustChange = true;
    }

    public static function logout(): void
    {
        $s = self::current();
        if ($s) {
            DB::run('UPDATE sessions SET revoked = 1 WHERE id = ?', [$s['sid']]);
            Audit::log('logout', ['actor' => (int)$s['id'], 'subject' => (int)$s['id']]);
        }
        self::setCookie('', time() - 3600);
        self::$current = null;
    }

    public static function revokeAll(int $userId): void
    {
        DB::run('UPDATE sessions SET revoked = 1 WHERE user_id = ?', [$userId]);
    }

    public static function publicUser(array $u): array
    {
        return [
            'id'                 => (int)$u['id'],
            'role'               => $u['role'],
            'username'           => $u['username'],
            'email'              => $u['email'],
            'full_name'          => $u['full_name'],
            'group_name'         => $u['group_name'],
            'must_change_secret' => (bool)$u['must_change_secret'],
            'daily_limit'        => $u['daily_limit'] === null ? null : (int)$u['daily_limit'],
        ];
    }
}
