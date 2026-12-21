<?php
declare(strict_types=1);

namespace PG;

/** Error que se devuelve al cliente como JSON con su código HTTP. */
final class ApiError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly string $errCode = 'error',
        public readonly array $extra = []
    ) {
        parent::__construct($message);
    }
}

/**
 * Configuración. Se lee de <PG_DATA_DIR>/config.ini y cada clave puede
 * sobrescribirse con una variable de entorno PG_<CLAVE>.
 */
final class Config
{
    private static ?array $c = null;

    public const DEFAULTS = [
        'APP_NAME'              => 'Pagos Panateca',
        'TIMEZONE'              => 'Atlantic/Canary',
        'EUR_PER_G'             => 0.5,
        'PUBLIC_URL'            => 'https://cifptonygallardo.sargo-kanyu.ts.net/pagospanateca/',
        'PIN_PEPPER'            => '',
        'COOKIE_SECURE'         => true,
        'PAYMENT_EXPIRY_MIN'    => 10,
        'RECHARGE_EXPIRY_MIN'   => 20,
        'MAX_PAYMENT_G'         => 40,
        'MAX_RECHARGE_G'        => 400,
        'DEFAULT_DAILY_LIMIT_G' => 20,
        'LOGIN_MAX_FAILS'       => 4,
        'LOGIN_WINDOW_MIN'      => 60,
        'LOCK_MIN'              => 60,
        'IP_MAX_FAILS'          => 25,
        'IP_WINDOW_MIN'         => 15,
        'SESSION_DAYS_USER'     => 30,
        'SESSION_HOURS_CAFE'    => 14,
        'SESSION_HOURS_ADMIN'   => 8,
        'ADMIN_IDLE_MIN'        => 30,
        'ALLOW_SELF_REGISTER'   => true,
        'REGISTER_MAX_PER_IP_H' => 5,
        'BACKUP_KEEP_DAYS'      => 30,
    ];

    public static function dataDir(): string
    {
        $d = getenv('PG_DATA_DIR') ?: ($_SERVER['PG_DATA_DIR'] ?? ($_SERVER['REDIRECT_PG_DATA_DIR'] ?? ''));
        if ($d === '' || $d === false) {
            $d = '/var/lib/tony-pagospanateca';
        }
        return rtrim((string)$d, '/\\');
    }

    public static function all(): array
    {
        if (self::$c !== null) {
            return self::$c;
        }
        $c = self::DEFAULTS;
        $file = self::dataDir() . '/config.ini';
        if (is_file($file)) {
            $ini = parse_ini_file($file, false, INI_SCANNER_TYPED);
            if (is_array($ini)) {
                foreach ($ini as $k => $v) {
                    $c[strtoupper((string)$k)] = $v;
                }
            }
        }
        foreach (array_keys($c) as $k) {
            $env = getenv('PG_' . $k);
            if ($env !== false && $env !== '') {
                $c[$k] = $env;
            }
        }
        return self::$c = $c;
    }

    public static function get(string $k): mixed
    {
        return self::all()[$k] ?? null;
    }

    public static function int(string $k): int
    {
        return (int)self::get($k);
    }

    public static function bool(string $k): bool
    {
        $v = self::get($k);
        return is_bool($v) ? $v : in_array(strtolower((string)$v), ['1', 'true', 'yes', 'on', 'si', 'sí'], true);
    }

    public static function reset(): void
    {
        self::$c = null;
    }
}

/** Fechas: se guarda en UTC; el «día» es el local de Canarias. */
final class Clock
{
    public static function now(int $offsetSeconds = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offsetSeconds);
    }

    public static function today(): string
    {
        $tz = new \DateTimeZone((string)Config::get('TIMEZONE'));
        return (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
    }

    /** Convierte una fecha UTC guardada a hora local legible. */
    public static function local(?string $utc, string $fmt = 'd/m/Y H:i'): string
    {
        if (!$utc) {
            return '';
        }
        $d = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        return $d->setTimezone(new \DateTimeZone((string)Config::get('TIMEZONE')))->format($fmt);
    }
}

/** Acceso a SQLite con transacciones atómicas (BEGIN IMMEDIATE). */
final class DB
{
    private static ?\PDO $pdo = null;
    private static int $depth = 0;

    public static function path(): string
    {
        return Config::dataDir() . '/pagos.sqlite';
    }

    public static function pdo(): \PDO
    {
        if (self::$pdo === null) {
            if (!is_file(self::path())) {
                throw new ApiError(503, 'El sistema aún no está inicializado.', 'not_initialized');
            }
            self::$pdo = self::open();
        }
        return self::$pdo;
    }

    public static function open(): \PDO
    {
        $pdo = new \PDO('sqlite:' . self::path(), null, null, [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_TIMEOUT            => 10,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = FULL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 10000');
        return self::$pdo = $pdo;
    }

    /**
     * Ejecuta $fn dentro de una transacción de escritura exclusiva.
     * Si falla cualquier paso se deshace todo: nunca queda un cobro a medias.
     */
    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if (self::$depth > 0) {
            return $fn($pdo);
        }
        $pdo->exec('BEGIN IMMEDIATE');
        self::$depth++;
        try {
            $r = $fn($pdo);
            self::$depth--;
            $pdo->exec('COMMIT');
            return $r;
        } catch (\Throwable $e) {
            self::$depth--;
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    public static function inTx(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Prepara y ejecuta enlazando cada valor con su tipo real. Importante en
     * SQLite: si los números viajaran como texto, comparaciones como
     * «balance - held >= :a» darían siempre falso.
     */
    private static function exec(string $sql, array $p): \PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        foreach ($p as $k => $v) {
            $name = is_int($k) ? $k + 1 : (str_starts_with((string)$k, ':') ? $k : ':' . $k);
            $type = match (true) {
                $v === null  => \PDO::PARAM_NULL,
                is_int($v)   => \PDO::PARAM_INT,
                is_bool($v)  => \PDO::PARAM_INT,
                default      => \PDO::PARAM_STR,
            };
            $st->bindValue($name, is_bool($v) ? (int)$v : $v, $type);
        }
        $st->execute();
        return $st;
    }

    public static function run(string $sql, array $p = []): int
    {
        return self::exec($sql, $p)->rowCount();
    }

    public static function insert(string $sql, array $p = []): int
    {
        self::run($sql, $p);
        return (int)self::pdo()->lastInsertId();
    }

    public static function one(string $sql, array $p = []): ?array
    {
        $r = self::exec($sql, $p)->fetch();
        return $r === false ? null : $r;
    }

    public static function all(string $sql, array $p = []): array
    {
        return self::exec($sql, $p)->fetchAll();
    }

    public static function val(string $sql, array $p = []): mixed
    {
        $v = self::exec($sql, $p)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function meta(string $k): ?string
    {
        $v = self::val('SELECT v FROM meta WHERE k = ?', [$k]);
        return $v === null ? null : (string)$v;
    }

    public static function setMeta(string $k, string $v): void
    {
        self::run('INSERT INTO meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v', [$k, $v]);
    }
}

/** Utilidades HTTP. */
final class Http
{
    public static function ip(): string
    {
        // En TGSERVER Apache ya pone la IP real (mod_remoteip tras Funnel).
        return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    }

    public static function method(): string
    {
        return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    /** Ruta base de la app, p. ej. "/pagospanateca/". */
    public static function basePath(): string
    {
        $s = (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $b = preg_replace('#/(api/)?[^/]*\.php$#', '/', $s) ?? '/';
        return $b === '' ? '/' : $b;
    }

    public static function body(): array
    {
        $raw = file_get_contents('php://input', false, null, 0, 65536);
        if ($raw === false || $raw === '') {
            return [];
        }
        $j = json_decode($raw, true);
        if (!is_array($j)) {
            throw new ApiError(400, 'Petición mal formada.', 'bad_json');
        }
        return $j;
    }

    public static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    }

    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

/** Validaciones de entrada. Todo lo que llega del cliente pasa por aquí. */
final class V
{
    public static function str(array $in, string $k, int $min, int $max, string $label, bool $required = true): ?string
    {
        $v = $in[$k] ?? null;
        if ($v === null || (is_string($v) && trim($v) === '')) {
            if ($required) {
                throw new ApiError(422, "Falta: $label.", 'validation', ['field' => $k]);
            }
            return null;
        }
        if (!is_string($v) && !is_int($v)) {
            throw new ApiError(422, "Valor no válido: $label.", 'validation', ['field' => $k]);
        }
        $v = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$v) ?? '');
        $len = mb_strlen($v);
        if ($len < $min || $len > $max) {
            throw new ApiError(422, "$label debe tener entre $min y $max caracteres.", 'validation', ['field' => $k]);
        }
        return $v;
    }

    public static function amount(array $in, string $k, int $max, string $label = 'la cantidad'): int
    {
        $v = $in[$k] ?? null;
        if (is_string($v) && preg_match('/^\d{1,6}$/', $v)) {
            $v = (int)$v;
        }
        if (!is_int($v) || $v < 1) {
            throw new ApiError(422, "Indica $label en Gallarditos (número entero mayor que 0).", 'validation', ['field' => $k]);
        }
        if ($v > $max) {
            throw new ApiError(422, "El máximo por operación es de $max Gallarditos.", 'validation', ['field' => $k]);
        }
        return $v;
    }

    public static function optInt(array $in, string $k, int $min, int $max, string $label): ?int
    {
        if (!array_key_exists($k, $in) || $in[$k] === null || $in[$k] === '') {
            return null;
        }
        $v = $in[$k];
        if (is_string($v) && preg_match('/^\d{1,6}$/', $v)) {
            $v = (int)$v;
        }
        if (!is_int($v) || $v < $min || $v > $max) {
            throw new ApiError(422, "$label debe ser un número entre $min y $max.", 'validation', ['field' => $k]);
        }
        return $v;
    }

    public static function idemKey(array $in): string
    {
        $k = $in['idempotency_key'] ?? '';
        if (!is_string($k) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $k)) {
            throw new ApiError(422, 'Falta la clave de operación (idempotency_key).', 'validation');
        }
        return $k;
    }

    public static function username(array $in, string $k = 'username'): string
    {
        $v = strtolower(trim((string)($in[$k] ?? '')));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,31}$/', $v)) {
            throw new ApiError(422, 'El usuario debe tener de 3 a 32 caracteres: letras minúsculas sin tilde, números, punto, guion o guion bajo.', 'validation', ['field' => $k]);
        }
        return $v;
    }

    public static function email(array $in, string $k = 'email', bool $required = false): ?string
    {
        $v = strtolower(trim((string)($in[$k] ?? '')));
        if ($v === '') {
            if ($required) {
                throw new ApiError(422, 'Falta el correo electrónico.', 'validation', ['field' => $k]);
            }
            return null;
        }
        if (strlen($v) > 120 || !filter_var($v, FILTER_VALIDATE_EMAIL)) {
            throw new ApiError(422, 'El correo electrónico no es válido.', 'validation', ['field' => $k]);
        }
        return $v;
    }

    public static function day(array $in, string $k): ?string
    {
        $v = $in[$k] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))) {
            throw new ApiError(422, 'Fecha no válida (AAAA-MM-DD).', 'validation', ['field' => $k]);
        }
        return $v;
    }
}

/** Conversión Gallarditos ↔ euros (solo para mostrar). */
function euros(int $g): string
{
    return number_format($g * (float)Config::get('EUR_PER_G'), 2, ',', '.') . ' €';
}
