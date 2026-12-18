<?php
declare(strict_types=1);

// Arranque común de la web, la API y la consola.
date_default_timezone_set('UTC'); // en la base todo va en UTC; se muestra en hora de Canarias

require __DIR__ . '/lib/Core.php';
require __DIR__ . '/lib/Security.php';
require __DIR__ . '/lib/Ledger.php';
require __DIR__ . '/lib/Users.php';

const PG_VERSION = '1.0.0';
const PG_SCHEMA_VERSION = 1;

/** Crea o actualiza la base de datos (se usa desde la consola). */
function pg_migrate(): void
{
    $pdo = \PG\DB::open();
    $pdo->exec((string)file_get_contents(__DIR__ . '/schema.sql'));
    \PG\DB::setMeta('schema_version', (string)PG_SCHEMA_VERSION);
}
