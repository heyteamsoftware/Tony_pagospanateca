<?php
declare(strict_types=1);

/*
 * Herramienta de consola de Pagos Panateca. Ejecutar en el servidor como www-data:
 *
 *   sudo -u www-data php app/cli.php init
 *   sudo -u www-data php app/cli.php crear-admin <usuario> "<Nombre y apellidos>" [correo]
 *   sudo -u www-data php app/cli.php crear-cafeteria <usuario> "<Nombre>"
 *   sudo -u www-data php app/cli.php desbloquear <usuario>
 *   sudo -u www-data php app/cli.php verificar
 *   sudo -u www-data php app/cli.php copia
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use PG\Audit;
use PG\Config;
use PG\DB;
use PG\Ledger;
use PG\Users;

function out(string $s): void { fwrite(STDOUT, $s . PHP_EOL); }
function fail(string $s): never { fwrite(STDERR, "ERROR: $s" . PHP_EOL); exit(1); }

/** Pide una contraseña sin mostrarla (o la toma de PG_NEW_SECRET). */
function ask_secret(string $label): string
{
    $env = getenv('PG_NEW_SECRET');
    if ($env !== false && $env !== '') {
        return $env;
    }
    if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_isatty') && posix_isatty(STDIN)) {
        fwrite(STDOUT, "$label (no se verá al escribir): ");
        shell_exec('stty -echo');
        $a = trim((string)fgets(STDIN));
        shell_exec('stty echo');
        fwrite(STDOUT, PHP_EOL . 'Repítela: ');
        shell_exec('stty -echo');
        $b = trim((string)fgets(STDIN));
        shell_exec('stty echo');
        fwrite(STDOUT, PHP_EOL);
        if ($a !== $b) {
            fail('No coinciden.');
        }
        return $a;
    }
    fwrite(STDOUT, "$label: ");
    return trim((string)fgets(STDIN));
}

$cmd = $argv[1] ?? 'ayuda';
$dir = Config::dataDir();

try {
    ejecutar($cmd, $argv, $dir);
} catch (PG\ApiError $e) {
    fail($e->getMessage());
} catch (\Throwable $e) {
    fail(get_class($e) . ': ' . $e->getMessage());
}

/** @param array<int, string> $argv */
function ejecutar(string $cmd, array $argv, string $dir): void
{
switch ($cmd) {
    case 'init':
        if (!is_dir($dir) && !mkdir($dir, 0770, true)) {
            fail("No puedo crear $dir");
        }
        $ini = "$dir/config.ini";
        if (!is_file($ini)) {
            $example = (string)file_get_contents(__DIR__ . '/config.ini.example');
            $pepper = bin2hex(random_bytes(32));
            $content = preg_replace('/^PIN_PEPPER\s*=.*$/m', 'PIN_PEPPER = "' . $pepper . '"', $example);
            file_put_contents($ini, $content);
            chmod($ini, 0640);
            out("Creado $ini (con PIN_PEPPER aleatorio: guárdalo en la copia de seguridad, sin él no valen los PIN).");
        } else {
            out("Ya existe $ini: no se toca.");
        }
        Config::reset();
        if (strlen((string)Config::get('PIN_PEPPER')) < 32) {
            fail('PIN_PEPPER vacío o corto en config.ini.');
        }
        pg_migrate();
        @chmod(DB::path(), 0660);
        out('Base de datos lista: ' . DB::path());
        out('Siguiente paso: php app/cli.php crear-admin <usuario> "<Nombre>"');
        break;

    case 'crear-admin':
    case 'crear-cafeteria':
        $role = $cmd === 'crear-admin' ? 'admin' : 'cafe';
        $username = $argv[2] ?? fail('Falta el usuario.');
        $name = $argv[3] ?? fail('Falta el nombre entre comillas.');
        $email = $argv[4] ?? null;
        $secret = ask_secret('Contraseña (mínimo 10 caracteres; vacío = generar una)');
        $r = Users::create(['role' => $role, 'username' => $username, 'full_name' => $name, 'email' => $email, 'secret' => $secret], null);
        out("Creado {$r['user']['username']} ({$r['user']['full_name']}) con rol $role.");
        if ($r['secret']) {
            out("Contraseña provisional (se pedirá cambiarla al entrar): {$r['secret']}");
        }
        break;

    case 'desbloquear':
        $username = $argv[2] ?? fail('Falta el usuario.');
        $u = DB::one('SELECT id FROM users WHERE username = ?', [$username]) ?? fail('No existe.');
        Users::unlock((int)$u['id'], 0);
        out("Desbloqueado $username.");
        break;

    case 'reiniciar-clave':
        $username = $argv[2] ?? fail('Falta el usuario.');
        $u = DB::one('SELECT id FROM users WHERE username = ?', [$username]) ?? fail('No existe.');
        $secret = ask_secret('Nueva contraseña o PIN (vacío = generar)');
        $r = Users::resetSecret((int)$u['id'], 0, $secret);
        out('Hecho. ' . ($secret === '' ? "Provisional: {$r['secret']}" : '') . ' Se pedirá cambiarla al entrar.');
        break;

    case 'verificar':
        $a = Audit::verify();
        $b = Ledger::verifyBalances();
        out('Cadena de auditoría: ' . ($a['ok'] ? "OK ({$a['rows']} registros)" : "ROTA en el registro {$a['broken_at']}"));
        out('Saldos = suma de movimientos: ' . ($b['ok'] ? 'OK' : 'DESCUADRE ' . json_encode($b['mismatches'])));
        exit($a['ok'] && $b['ok'] ? 0 : 2);

    case 'copia':
        $dest = $argv[2] ?? ($dir . '/copias/manual-' . gmdate('Ymd-His') . '.sqlite');
        @mkdir(dirname($dest), 0770, true);
        DB::pdo()->exec('VACUUM INTO ' . DB::pdo()->quote($dest));
        out("Copia hecha: $dest");
        break;

    default:
        out('Uso: php app/cli.php init | crear-admin <usuario> "<Nombre>" [correo] | crear-cafeteria <usuario> "<Nombre>" | desbloquear <usuario> | reiniciar-clave <usuario> | verificar | copia [destino]');
}
}
