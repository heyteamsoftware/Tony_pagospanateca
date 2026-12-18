<?php
declare(strict_types=1);

// Controlador frontal de la API: /pagospanateca/api/<ruta>
require __DIR__ . '/../app/bootstrap.php';

use PG\ApiError;
use PG\Http;

Http::securityHeaders();

try {
    $path = (string)($_GET['r'] ?? '');
    if ($path === '') {
        $uri = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
        $pos = strpos($uri, '/api/');
        $path = $pos === false ? '' : substr($uri, $pos + 5);
    }
    $path = trim($path, '/');
    $method = Http::method();

    // Solo peticiones del propio sitio para escrituras (además del token CSRF).
    // Detrás de Tailscale Funnel el Host puede no ser el público: se aceptan
    // el Host, el X-Forwarded-Host y el de PUBLIC_URL.
    if ($method !== 'GET' && isset($_SERVER['HTTP_ORIGIN'])) {
        $originHost = strtolower((string)parse_url((string)$_SERVER['HTTP_ORIGIN'], PHP_URL_HOST));
        $allowed = array_filter(array_map(
            fn($h) => strtolower(explode(':', trim(explode(',', (string)$h)[0]))[0]),
            [$_SERVER['HTTP_HOST'] ?? '', $_SERVER['HTTP_X_FORWARDED_HOST'] ?? '', (string)parse_url((string)\PG\Config::get('PUBLIC_URL'), PHP_URL_HOST)]
        ));
        if ($originHost === '' || !in_array($originHost, $allowed, true)) {
            throw new ApiError(403, 'Origen no permitido.', 'bad_origin');
        }
    }

    $routes = require __DIR__ . '/../app/routes.php';
    $allowed = [];
    foreach ($routes as [$m, $pattern, $fn]) {
        $args = [];
        if ($pattern[0] === '#') {
            if (!preg_match($pattern, $path, $mm)) {
                continue;
            }
            $args = array_map('intval', array_slice($mm, 1));
        } elseif ($pattern !== $path) {
            continue;
        }
        if ($m !== $method) {
            $allowed[] = $m;
            continue;
        }
        $result = $fn(...$args);
        try {
            \PG\Maintenance::dailyBackup();
        } catch (\Throwable $e) {
            error_log('[pagospanateca] mantenimiento: ' . $e->getMessage());
        }
        Http::json($result);
    }
    if ($allowed) {
        header('Allow: ' . implode(', ', array_unique($allowed)));
        throw new ApiError(405, 'Método no permitido.', 'method');
    }
    throw new ApiError(404, 'Ruta no encontrada.', 'not_found');
} catch (ApiError $e) {
    Http::json(['error' => $e->errCode, 'message' => $e->getMessage()] + $e->extra, $e->status);
} catch (\Throwable $e) {
    error_log('[pagospanateca] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $busy = $e instanceof \PDOException && str_contains($e->getMessage(), 'locked');
    Http::json([
        'error'   => $busy ? 'busy' : 'server',
        'message' => $busy ? 'El sistema está muy ocupado. Inténtalo de nuevo en un momento.' : 'Error interno. Si se repite, avisa en Jefatura.',
    ], $busy ? 503 : 500);
}
