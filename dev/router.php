<?php
// Router para pruebas en local con el servidor integrado de PHP
// (imita el .htaccess de Apache). Uso: dev/servir.ps1
$web = dirname(__DIR__) . '/web';
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
// En el servidor la app cuelga de /pagospanateca/: aquí se quita ese prefijo.
if (preg_match('#^/pagospanateca(/.*)?$#', $uri, $m)) {
    header('Location: ' . ($m[1] ?? '/'), true, 302);
    return true;
}

if (preg_match('#^/app(/|$)#', $uri) || preg_match('#/\.|\.(sqlite|ini|sql|md)$#', $uri)) {
    http_response_code(404);
    readfile("$web/404.html");
    return true;
}
if (str_starts_with($uri, '/api/')) {
    $_SERVER['SCRIPT_NAME'] = '/api/index.php';
    require "$web/api/index.php";
    return true;
}
if ($uri === '/' || $uri === '/qr' || $uri === '/index.php') {
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    require "$web/index.php";
    return true;
}
if (is_file($web . $uri)) {
    if (str_ends_with($uri, '.html')) {
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; manifest-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    }
    return false; // fichero estático
}
http_response_code(404);
readfile("$web/404.html");
return true;
