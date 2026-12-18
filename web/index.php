<?php
declare(strict_types=1);

/*
 * Puerta de entrada (a donde apunta el QR estático de la cafetería).
 *   - Sin sesión      → pantalla de entrar / registrarse
 *   - Cliente         → panel de pago
 *   - Cafetería       → pantalla de barra
 *   - Administración  → panel de administración
 */
require __DIR__ . '/app/bootstrap.php';

use PG\Auth;

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

try {
    PG\Maintenance::countVisit();
    $s = Auth::current();
} catch (PG\ApiError $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Pagos Panateca todavía no está listo. Inténtalo más tarde.\n";
    exit;
}

$dest = match ($s['role'] ?? null) {
    'user'  => 'app.html',
    'cafe'  => 'barra.html',
    'admin' => 'admin.html',
    default => 'entrar.html',
};
header('Location: ' . $dest, true, 302);
