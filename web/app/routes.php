<?php
declare(strict_types=1);

/**
 * Tabla de rutas de la API.  [método, patrón, función]
 * Cada función empieza por Auth::require(<roles>): así cada endpoint
 * queda protegido por rol (admin | cafe | user).
 */

use PG\ApiError;
use PG\Audit;
use PG\Auth;
use PG\Clock;
use PG\Config;
use PG\DB;
use PG\Ledger;
use PG\Maintenance;
use PG\Users;
use PG\V;

$q = $_GET;

return [
    // ---------------------------------------------------------- público
    ['GET', 'public/info', function () {
        return [
            'app'           => Config::get('APP_NAME'),
            'eur_per_g'     => (float)Config::get('EUR_PER_G'),
            'allow_register'=> Config::bool('ALLOW_SELF_REGISTER'),
            'max_fails'     => Config::int('LOGIN_MAX_FAILS'),
            'visits'        => Maintenance::totalVisits(),
        ];
    }],

    // ---------------------------------------------------------- autenticación
    ['POST', 'auth/login', function () {
        $in = \PG\Http::body();
        $login = V::str($in, 'login', 3, 120, 'El usuario o correo');
        $secret = (string)($in['secret'] ?? '');
        if ($secret === '' || strlen($secret) > 128) {
            throw new ApiError(422, 'Escribe tu PIN.', 'validation', ['field' => 'secret']);
        }
        return Auth::login($login, $secret);
    }],
    ['POST', 'auth/logout', function () {
        Auth::allowMustChange();
        if (Auth::current()) {
            Auth::require();
        }
        Auth::logout();
        return ['ok' => true];
    }],
    ['GET', 'auth/me', function () {
        $s = Auth::current();
        if (!$s) {
            return ['user' => null];
        }
        return ['user' => Auth::publicUser($s), 'csrf' => $s['csrf']];
    }],
    ['POST', 'auth/register', function () {
        return Users::register(\PG\Http::body());
    }],
    ['POST', 'auth/change-secret', function () {
        Auth::allowMustChange();
        $s = Auth::require();
        $in = \PG\Http::body();
        Users::changeOwnSecret($s, (string)($in['current'] ?? ''), (string)($in['new'] ?? ''));
        return ['ok' => true];
    }],

    // ---------------------------------------------------------- cliente
    ['GET', 'me/wallet', function () {
        $s = Auth::require('user');
        return ['account' => Ledger::account((int)$s['id']), 'pending' => Ledger::pendingForUser((int)$s['id'])];
    }],
    ['GET', 'me/history', function () use ($q) {
        $s = Auth::require('user');
        $limit = min(100, max(1, (int)($q['limit'] ?? 50)));
        $offset = max(0, (int)($q['offset'] ?? 0));
        return Ledger::history((int)$s['id'], $limit, $offset);
    }],
    ['POST', 'me/payments', function () {
        $s = Auth::require('user');
        $in = \PG\Http::body();
        $amount = V::amount($in, 'amount', Config::int('MAX_PAYMENT_G'));
        $note = V::str($in, 'note', 1, 80, 'La nota', false);
        return Ledger::createPayment((int)$s['id'], $amount, V::idemKey($in), $note);
    }],
    ['GET', '#^me/payments/(\d+)$#', function (int $id) {
        $s = Auth::require('user');
        return ['request' => Ledger::getForUser((int)$s['id'], $id), 'account' => Ledger::account((int)$s['id'])];
    }],
    ['POST', '#^me/payments/(\d+)/cancel$#', function (int $id) {
        $s = Auth::require('user');
        return ['request' => Ledger::cancelByUser((int)$s['id'], $id)];
    }],

    // -------------------------------------------- solicitudes de recarga (QR de Jefatura)
    ['GET', 'me/recharges/pending', function () {
        $s = Auth::require('user');
        return ['request' => Ledger::pendingRechargeForUser((int)$s['id'])];
    }],
    ['POST', 'me/recharges', function () {
        $s = Auth::require('user');
        $in = \PG\Http::body();
        $amount = V::amount($in, 'amount', Config::int('MAX_RECHARGE_G'));
        return Ledger::createRechargeRequest((int)$s['id'], $amount, V::idemKey($in));
    }],
    ['GET', '#^me/recharges/(\d+)$#', function (int $id) {
        $s = Auth::require('user');
        return ['request' => Ledger::getRechargeForUser((int)$s['id'], $id), 'account' => Ledger::account((int)$s['id'])];
    }],
    ['POST', '#^me/recharges/(\d+)/cancel$#', function (int $id) {
        $s = Auth::require('user');
        return ['request' => Ledger::cancelRechargeByUser((int)$s['id'], $id)];
    }],

    // ---------------------------------------------------------- cafetería
    ['GET', 'cafe/queue', function () use ($q) {
        Auth::require('cafe', 'admin');
        $v = isset($q['v']) ? (int)$q['v'] : -1;
        Ledger::expireStale();
        if ($v >= 0 && $v === Ledger::queueVersion()) {
            return ['changed' => false, 'version' => $v, 'server_time' => Clock::now()];
        }
        return ['changed' => true] + Ledger::queue();
    }],
    ['POST', '#^cafe/payments/(\d+)/confirm$#', function (int $id) {
        $s = Auth::require('cafe', 'admin');
        return Ledger::confirm($id, (int)$s['id']);
    }],
    ['POST', '#^cafe/payments/(\d+)/reject$#', function (int $id) {
        $s = Auth::require('cafe', 'admin');
        $in = \PG\Http::body();
        return Ledger::reject($id, (int)$s['id'], V::str($in, 'reason', 2, 120, 'El motivo', false));
    }],
    ['GET', 'cafe/summary', function () use ($q) {
        Auth::require('cafe', 'admin');
        return Ledger::daySummary(V::day($q, 'day') ?? Clock::today());
    }],

    // ---------------------------------------------------------- administración
    ['GET', 'admin/stats', function () {
        Auth::require('admin');
        $today = Clock::today();
        return [
            'users'          => (int)DB::val("SELECT COUNT(*) FROM users WHERE role = 'user' AND status = 'active'"),
            'pending'        => (int)DB::val("SELECT COUNT(*) FROM users WHERE status = 'pending'"),
            'locked'         => (int)DB::val('SELECT COUNT(*) FROM users WHERE locked_until > ?', [Clock::now()]),
            'circulating'    => (int)DB::val('SELECT COALESCE(SUM(balance), 0) FROM accounts'),
            'held'           => (int)DB::val('SELECT COALESCE(SUM(held), 0) FROM accounts'),
            'recharged_today'=> (int)DB::val("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE type = 'recharge' AND created_day = ?", [$today]),
            'paid_today'     => (int)DB::val("SELECT COALESCE(SUM(-amount), 0) FROM transactions WHERE type = 'payment' AND created_day = ?", [$today]),
            'eur_per_g'      => (float)Config::get('EUR_PER_G'),
            'visits'         => Maintenance::totalVisits(),
            'default_limit'  => Users::defaultLimit(),
            'max_recharge'   => Config::int('MAX_RECHARGE_G'),
            'public_url'     => Config::get('PUBLIC_URL'),
        ];
    }],
    ['GET', 'admin/users', function () use ($q) {
        Auth::require('admin');
        return ['users' => Users::search($q)];
    }],
    ['POST', 'admin/users', function () {
        $s = Auth::require('admin');
        return Users::create(\PG\Http::body(), (int)$s['id']);
    }],
    ['GET', '#^admin/users/(\d+)$#', function (int $id) {
        Auth::require('admin');
        $u = Users::get($id);
        $out = ['user' => Users::view($u)];
        if ($u['role'] === 'user') {
            $out['account'] = Ledger::account($id);
            $out['history'] = Ledger::history($id, 100);
        }
        return $out;
    }],
    ['PATCH', '#^admin/users/(\d+)$#', function (int $id) {
        $s = Auth::require('admin');
        return ['user' => Users::update($id, \PG\Http::body(), (int)$s['id'])];
    }],
    ['POST', '#^admin/users/(\d+)/reset-secret$#', function (int $id) {
        $s = Auth::require('admin');
        $in = \PG\Http::body();
        return Users::resetSecret($id, (int)$s['id'], isset($in['secret']) ? (string)$in['secret'] : null);
    }],
    ['POST', '#^admin/users/(\d+)/unlock$#', function (int $id) {
        $s = Auth::require('admin');
        return ['user' => Users::unlock($id, (int)$s['id'])];
    }],
    ['POST', '#^admin/users/(\d+)/recharge$#', function (int $id) {
        $s = Auth::require('admin');
        $in = \PG\Http::body();
        $amount = V::amount($in, 'amount', Config::int('MAX_RECHARGE_G'), 'la recarga');
        return Ledger::recharge($id, $amount, (int)$s['id'], V::idemKey($in), V::str($in, 'note', 1, 120, 'La nota', false));
    }],
    ['GET', 'admin/recharge-queue', function () use ($q) {
        Auth::require('admin');
        $v = isset($q['v']) ? (int)$q['v'] : -1;
        Ledger::expireStaleRecharges();
        if ($v >= 0 && $v === Ledger::rechargeQueueVersion()) {
            return ['changed' => false, 'version' => $v, 'server_time' => Clock::now()];
        }
        return ['changed' => true] + Ledger::rechargeQueue();
    }],
    ['POST', '#^admin/recharge-requests/(\d+)/confirm$#', function (int $id) {
        $s = Auth::require('admin');
        $in = \PG\Http::body();
        $amount = V::optInt($in, 'amount', 1, Config::int('MAX_RECHARGE_G'), 'El importe');
        $note = V::str($in, 'note', 1, 120, 'La nota', false);
        return Ledger::confirmRechargeRequest($id, (int)$s['id'], $amount, $note);
    }],
    ['POST', '#^admin/recharge-requests/(\d+)/reject$#', function (int $id) {
        $s = Auth::require('admin');
        $in = \PG\Http::body();
        return Ledger::rejectRechargeRequest($id, (int)$s['id'], V::str($in, 'reason', 2, 120, 'El motivo', false));
    }],

    ['GET', 'admin/transactions', function () use ($q) {
        Auth::require('admin');
        [$where, $p] = admin_tx_filters($q);
        $limit = min(500, max(1, (int)($q['limit'] ?? 100)));
        $offset = max(0, (int)($q['offset'] ?? 0));
        $rows = DB::all(
            "SELECT t.*, u.full_name, a.full_name AS actor_name,
                    (SELECT COALESCE(SUM(ABS(r.amount)), 0) FROM transactions r WHERE r.reverses_tx_id = t.id) AS reversed
               FROM transactions t JOIN users u ON u.id = t.user_id LEFT JOIN users a ON a.id = t.actor_id
              $where ORDER BY t.id DESC LIMIT $limit OFFSET $offset",
            $p
        );
        $total = (int)DB::val("SELECT COUNT(*) FROM transactions t JOIN users u ON u.id = t.user_id $where", $p);
        return ['total' => $total, 'rows' => array_map([Ledger::class, 'txView'], $rows)];
    }],
    ['GET', 'admin/transactions.csv', function () use ($q) {
        Auth::require('admin');
        [$where, $p] = admin_tx_filters($q);
        $rows = DB::all(
            "SELECT t.id, t.created_at, t.type, t.amount, t.balance_after, t.payment_request_id, t.reverses_tx_id, t.note,
                    u.username, u.full_name, u.group_name, a.username AS actor
               FROM transactions t JOIN users u ON u.id = t.user_id LEFT JOIN users a ON a.id = t.actor_id
              $where ORDER BY t.id",
            $p
        );
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="movimientos-gallarditos-' . Clock::today() . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $safe = fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
        fputcsv($out, ['id', 'fecha_hora_canarias', 'tipo', 'gallarditos', 'euros', 'saldo_despues', 'solicitud', 'revierte_a', 'nota', 'usuario', 'nombre', 'grupo', 'realizado_por'], ';', '"', '');
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['id'], Clock::local($r['created_at'], 'Y-m-d H:i:s'), $r['type'], $r['amount'],
                number_format($r['amount'] * (float)Config::get('EUR_PER_G'), 2, ',', ''), $r['balance_after'],
                $r['payment_request_id'], $r['reverses_tx_id'], $safe($r['note']), $safe($r['username']),
                $safe($r['full_name']), $safe($r['group_name']), $safe($r['actor']),
            ], ';', '"', '');
        }
        fclose($out);
        exit;
    }],
    ['POST', '#^admin/transactions/(\d+)/reverse$#', function (int $id) {
        $s = Auth::require('admin');
        $in = \PG\Http::body();
        $amount = isset($in['amount']) && $in['amount'] !== '' && $in['amount'] !== null ? V::amount($in, 'amount', 100000) : null;
        $reason = V::str($in, 'reason', 3, 200, 'El motivo');
        return Ledger::reverse($id, $amount, (int)$s['id'], $reason, V::idemKey($in));
    }],
    ['GET', 'admin/payment-requests', function () use ($q) {
        Auth::require('admin');
        Ledger::expireStale();
        $day = V::day($q, 'day') ?? Clock::today();
        $rows = DB::all('SELECT p.*, u.full_name, u.username, u.group_name FROM payment_requests p JOIN users u ON u.id = p.user_id WHERE p.created_day = ? ORDER BY p.id DESC', [$day]);
        return ['rows' => array_map([Ledger::class, 'requestView'], $rows)];
    }],
    ['GET', 'admin/audit', function () use ($q) {
        Auth::require('admin');
        $where = [];
        $p = [];
        if (!empty($q['event']) && is_string($q['event'])) { $where[] = 'l.event = :event'; $p['event'] = $q['event']; }
        if (!empty($q['user_id'])) { $where[] = '(l.subject_user_id = :uid OR l.actor_id = :uid)'; $p['uid'] = (int)$q['user_id']; }
        if ($d = V::day($q, 'from')) { $where[] = 'l.created_at >= :from'; $p['from'] = local_day_start_utc($d); }
        if ($d = V::day($q, 'to')) { $where[] = 'l.created_at < :to'; $p['to'] = local_day_start_utc($d, 1); }
        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $limit = min(500, max(1, (int)($q['limit'] ?? 100)));
        $offset = max(0, (int)($q['offset'] ?? 0));
        $rows = DB::all(
            "SELECT l.*, a.full_name AS actor_name, s.full_name AS subject_name
               FROM audit_log l LEFT JOIN users a ON a.id = l.actor_id LEFT JOIN users s ON s.id = l.subject_user_id
               $w ORDER BY l.id DESC LIMIT $limit OFFSET $offset",
            $p
        );
        $total = (int)DB::val("SELECT COUNT(*) FROM audit_log l $w", $p);
        return ['total' => $total, 'rows' => array_map(fn($r) => [
            'id' => (int)$r['id'], 'created_at' => $r['created_at'], 'event' => $r['event'],
            'actor_name' => $r['actor_name'], 'subject_name' => $r['subject_name'],
            'actor_id' => $r['actor_id'] === null ? null : (int)$r['actor_id'],
            'subject_user_id' => $r['subject_user_id'] === null ? null : (int)$r['subject_user_id'],
            'amount' => $r['amount'] === null ? null : (int)$r['amount'],
            'ref_type' => $r['ref_type'], 'ref_id' => $r['ref_id'] === null ? null : (int)$r['ref_id'],
            'ip' => $r['ip'], 'details' => $r['details'] ? json_decode($r['details'], true) : null,
            'hash' => substr((string)$r['hash'], 0, 12),
        ], $rows)];
    }],
    ['GET', 'admin/integrity', function () {
        $s = Auth::require('admin');
        $chain = Audit::verify();
        $bal = Ledger::verifyBalances();
        Audit::log('integrity_check', ['actor' => (int)$s['id'], 'details' => ['cadena_ok' => $chain['ok'], 'saldos_ok' => $bal['ok']]]);
        return ['audit_chain' => $chain, 'balances' => $bal];
    }],
];

/** Filtros comunes del listado/CSV de movimientos. */
function admin_tx_filters(array $q): array
{
    $where = [];
    $p = [];
    if (!empty($q['user_id'])) { $where[] = 't.user_id = :uid'; $p['uid'] = (int)$q['user_id']; }
    if (!empty($q['type']) && in_array($q['type'], ['recharge', 'payment', 'reversal'], true)) { $where[] = 't.type = :type'; $p['type'] = $q['type']; }
    if ($d = V::day($q, 'from')) { $where[] = 't.created_day >= :from'; $p['from'] = $d; }
    if ($d = V::day($q, 'to')) { $where[] = 't.created_day <= :to'; $p['to'] = $d; }
    if (!empty($q['q']) && is_string($q['q'])) { $where[] = '(u.full_name LIKE :q OR u.username LIKE :q)'; $p['q'] = '%' . mb_substr($q['q'], 0, 60) . '%'; }
    return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $p];
}

/** Inicio de un día local de Canarias expresado en UTC. */
function local_day_start_utc(string $day, int $plusDays = 0): string
{
    $d = new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone((string)Config::get('TIMEZONE')));
    if ($plusDays) {
        $d = $d->modify("+$plusDays day");
    }
    return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
