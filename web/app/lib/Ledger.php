<?php
declare(strict_types=1);

namespace PG;

/**
 * Movimientos de dinero. Reglas:
 *  - Todo ocurre dentro de DB::tx (BEGIN IMMEDIATE): o se hace entero o nada.
 *  - Las actualizaciones de saldo llevan la condición en el propio UPDATE
 *    (saldo suficiente, límite diario) y se comprueba que afectó a 1 fila.
 *  - Toda operación que llega del cliente lleva idempotency_key: si se
 *    repite (corte de red, doble toque), se devuelve el resultado anterior.
 *  - Al ENVIAR un pago se RETIENE el importe (held); al CONFIRMAR en barra
 *    se descuenta de verdad; al RECHAZAR, CANCELAR o CADUCAR se libera.
 */
final class Ledger
{
    public static function account(int $userId): array
    {
        $a = DB::one(
            'SELECT a.*, u.daily_limit FROM accounts a JOIN users u ON u.id = a.user_id WHERE a.user_id = ?',
            [$userId]
        );
        if (!$a) {
            throw new ApiError(404, 'Esta cuenta no tiene monedero.', 'no_account');
        }
        $today = Clock::today();
        $spent = $a['spent_date'] === $today ? (int)$a['spent_day'] : 0;
        $limit = $a['daily_limit'] === null ? null : (int)$a['daily_limit'];
        $available = (int)$a['balance'] - (int)$a['held'];
        $remainingToday = $limit === null ? null : max(0, $limit - $spent - (int)$a['held']);
        return [
            'balance'         => (int)$a['balance'],
            'held'            => (int)$a['held'],
            'available'       => $available,
            'spent_today'     => $spent,
            'daily_limit'     => $limit,
            'remaining_today' => $remainingToday,
            'can_spend'       => $remainingToday === null ? $available : min($available, $remainingToday),
            'eur_per_g'       => (float)Config::get('EUR_PER_G'),
        ];
    }

    /** Aumenta el contador de cambios de la cola (para el sondeo de la barra). */
    private static function bumpQueue(): void
    {
        DB::run("INSERT INTO meta (k, v) VALUES ('queue_version', '1')
                 ON CONFLICT(k) DO UPDATE SET v = CAST(v AS INTEGER) + 1");
    }

    public static function queueVersion(): int
    {
        return (int)(DB::meta('queue_version') ?? 0);
    }

    /** Caduca las solicitudes pendientes demasiado antiguas y libera lo retenido. */
    public static function expireStale(): int
    {
        $limit = Clock::now(-60 * Config::int('PAYMENT_EXPIRY_MIN'));
        $old = DB::val("SELECT COUNT(*) FROM payment_requests WHERE status = 'pending' AND created_at < ?", [$limit]);
        if (!(int)$old) {
            return 0;
        }
        return DB::tx(function () use ($limit): int {
            $rows = DB::all("SELECT * FROM payment_requests WHERE status = 'pending' AND created_at < ?", [$limit]);
            foreach ($rows as $r) {
                self::release($r, 'expired', null, 'Caducada sin confirmar');
            }
            return count($rows);
        });
    }

    /** Libera la retención de una solicitud pendiente y la cierra con $status. */
    private static function release(array $req, string $status, ?int $actor, ?string $reason): void
    {
        $n = DB::run(
            "UPDATE payment_requests SET status = ?, resolved_at = ?, resolved_by = ?, reject_reason = ?
              WHERE id = ? AND status = 'pending'",
            [$status, Clock::now(), $actor, $reason, $req['id']]
        );
        if ($n !== 1) {
            return; // otro proceso ya la cerró
        }
        DB::run('UPDATE accounts SET held = MAX(held - ?, 0), updated_at = ? WHERE user_id = ?', [$req['amount'], Clock::now(), $req['user_id']]);
        $event = ['expired' => 'payment_expired', 'rejected' => 'payment_rejected', 'cancelled' => 'payment_cancelled'][$status] ?? 'payment_released';
        Audit::log($event, [
            'actor' => $actor, 'subject' => (int)$req['user_id'], 'amount' => (int)$req['amount'],
            'ref_type' => 'payment_request', 'ref_id' => (int)$req['id'],
            'details' => $reason ? ['motivo' => $reason] : null,
        ]);
        self::bumpQueue();
    }

    public static function requestView(array $r): array
    {
        return [
            'id'            => (int)$r['id'],
            'user_id'       => (int)$r['user_id'],
            'full_name'     => $r['full_name'] ?? null,
            'username'      => $r['username'] ?? null,
            'group_name'    => $r['group_name'] ?? null,
            'amount'        => (int)$r['amount'],
            'status'        => $r['status'],
            'code'          => $r['code'],
            'note'          => $r['note'],
            'created_at'    => $r['created_at'],
            'resolved_at'   => $r['resolved_at'],
            'reject_reason' => $r['reject_reason'],
            'tx_id'         => $r['tx_id'] === null ? null : (int)$r['tx_id'],
        ];
    }

    private static function loadRequest(int $id): ?array
    {
        return DB::one(
            'SELECT p.*, u.full_name, u.username, u.group_name FROM payment_requests p JOIN users u ON u.id = p.user_id WHERE p.id = ?',
            [$id]
        );
    }

    // ------------------------------------------------------------------
    //  Cliente: enviar un pago a la barra
    // ------------------------------------------------------------------
    public static function createPayment(int $userId, int $amount, string $key, ?string $note): array
    {
        self::expireStale();
        return DB::tx(function () use ($userId, $amount, $key, $note): array {
            $prev = DB::one('SELECT id FROM payment_requests WHERE user_id = ? AND idempotency_key = ?', [$userId, $key]);
            if ($prev) {
                return ['request' => self::requestView(self::loadRequest((int)$prev['id'])), 'replayed' => true];
            }
            $pending = DB::one("SELECT id FROM payment_requests WHERE user_id = ? AND status = 'pending'", [$userId]);
            if ($pending) {
                throw new ApiError(409, 'Ya tienes un pago esperando confirmación en la barra. Espera a que lo confirmen o cancélalo.', 'already_pending', ['request_id' => (int)$pending['id']]);
            }
            $acc = self::account($userId);
            if ($acc['available'] < $amount) {
                throw new ApiError(422, "Saldo insuficiente: tienes {$acc['available']} Gallarditos disponibles (" . euros($acc['available']) . ').', 'insufficient_funds', ['available' => $acc['available']]);
            }
            if ($acc['daily_limit'] !== null && $acc['remaining_today'] < $amount) {
                throw new ApiError(422, "Superas tu límite diario de {$acc['daily_limit']} Gallarditos. Hoy aún puedes gastar {$acc['remaining_today']}.", 'daily_limit', ['remaining_today' => $acc['remaining_today']]);
            }
            $today = Clock::today();
            $now = Clock::now();
            // Retención atómica: la condición va en el propio UPDATE.
            $n = DB::run(
                'UPDATE accounts SET held = held + :a, updated_at = :now
                  WHERE user_id = :u AND balance - held >= :a
                    AND (:lim IS NULL OR (CASE WHEN spent_date = :t THEN spent_day ELSE 0 END) + held + :a <= :lim)',
                ['a' => $amount, 'now' => $now, 'u' => $userId, 'lim' => $acc['daily_limit'], 't' => $today]
            );
            if ($n !== 1) {
                throw new ApiError(409, 'Tu saldo ha cambiado mientras pagabas. Vuelve a intentarlo.', 'conflict');
            }
            $code = (string)random_int(100, 999);
            $id = DB::insert(
                "INSERT INTO payment_requests (user_id, amount, status, code, idempotency_key, note, created_at, created_day)
                 VALUES (?, ?, 'pending', ?, ?, ?, ?, ?)",
                [$userId, $amount, $code, $key, $note, $now, $today]
            );
            Audit::log('payment_requested', [
                'actor' => $userId, 'subject' => $userId, 'amount' => $amount,
                'ref_type' => 'payment_request', 'ref_id' => $id,
            ]);
            self::bumpQueue();
            return ['request' => self::requestView(self::loadRequest($id)), 'replayed' => false];
        });
    }

    public static function cancelByUser(int $userId, int $reqId): array
    {
        return DB::tx(function () use ($userId, $reqId): array {
            $r = DB::one('SELECT * FROM payment_requests WHERE id = ? AND user_id = ?', [$reqId, $userId]);
            if (!$r) {
                throw new ApiError(404, 'No se encuentra ese pago.', 'not_found');
            }
            if ($r['status'] === 'pending') {
                self::release($r, 'cancelled', $userId, 'Cancelado por el cliente');
            } elseif ($r['status'] !== 'cancelled') {
                throw new ApiError(409, 'Ese pago ya no se puede cancelar (estado: ' . self::statusLabel($r['status']) . ').', 'not_pending');
            }
            return self::requestView(self::loadRequest($reqId));
        });
    }

    public static function getForUser(int $userId, int $reqId): array
    {
        self::expireStale();
        $r = self::loadRequest($reqId);
        if (!$r || (int)$r['user_id'] !== $userId) {
            throw new ApiError(404, 'No se encuentra ese pago.', 'not_found');
        }
        return self::requestView($r);
    }

    public static function pendingForUser(int $userId): ?array
    {
        self::expireStale();
        $r = DB::one("SELECT id FROM payment_requests WHERE user_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$userId]);
        return $r ? self::requestView(self::loadRequest((int)$r['id'])) : null;
    }

    // ------------------------------------------------------------------
    //  Barra: confirmar o rechazar
    // ------------------------------------------------------------------
    public static function confirm(int $reqId, int $cafeId): array
    {
        self::expireStale();
        $res = DB::tx(function () use ($reqId, $cafeId): array {
            $r = self::loadRequest($reqId);
            if (!$r) {
                throw new ApiError(404, 'No se encuentra esa solicitud.', 'not_found');
            }
            if ($r['status'] === 'confirmed') {
                return ['request' => self::requestView($r), 'replayed' => true];
            }
            if ($r['status'] !== 'pending') {
                throw new ApiError(409, 'Esta solicitud ya está ' . self::statusLabel($r['status']) . '.', 'not_pending', ['status' => $r['status']]);
            }
            $a = (int)$r['amount'];
            $today = Clock::today();
            $now = Clock::now();
            // Validación de saldo en tiempo real y descuento definitivo, en un solo paso.
            $n = DB::run(
                'UPDATE accounts
                    SET balance = balance - :a, held = held - :a,
                        spent_day = CASE WHEN spent_date = :t THEN spent_day + :a ELSE :a END,
                        spent_date = :t, updated_at = :now
                  WHERE user_id = :u AND held >= :a AND balance >= :a',
                ['a' => $a, 't' => $today, 'now' => $now, 'u' => $r['user_id']]
            );
            if ($n !== 1) {
                // Se rechaza y se libera la retención (se guarda), y luego se avisa.
                self::release($r, 'rejected', $cafeId, 'Saldo insuficiente al confirmar');
                return ['failed' => true];
            }
            $after = (int)DB::val('SELECT balance FROM accounts WHERE user_id = ?', [$r['user_id']]);
            $txId = DB::insert(
                "INSERT INTO transactions (user_id, type, amount, balance_after, payment_request_id, actor_id, idempotency_key, created_at, created_day)
                 VALUES (?, 'payment', ?, ?, ?, ?, ?, ?, ?)",
                [$r['user_id'], -$a, $after, $r['id'], $cafeId, 'pago-' . $r['id'], $now, $today]
            );
            $n = DB::run(
                "UPDATE payment_requests SET status = 'confirmed', resolved_at = ?, resolved_by = ?, tx_id = ? WHERE id = ? AND status = 'pending'",
                [$now, $cafeId, $txId, $r['id']]
            );
            if ($n !== 1) {
                throw new ApiError(409, 'La solicitud cambió mientras se confirmaba. Inténtalo de nuevo.', 'conflict');
            }
            Audit::log('payment_confirmed', [
                'actor' => $cafeId, 'subject' => (int)$r['user_id'], 'amount' => $a,
                'ref_type' => 'transaction', 'ref_id' => $txId,
                'details' => ['solicitud' => (int)$r['id'], 'saldo_despues' => $after],
            ]);
            self::bumpQueue();
            return ['request' => self::requestView(self::loadRequest($reqId)), 'replayed' => false];
        });
        if (!empty($res['failed'])) {
            throw new ApiError(409, 'No se pudo cobrar: el saldo ya no es suficiente. La solicitud se ha rechazado.', 'insufficient_funds');
        }
        return $res;
    }

    public static function reject(int $reqId, int $cafeId, ?string $reason): array
    {
        self::expireStale();
        return DB::tx(function () use ($reqId, $cafeId, $reason): array {
            $r = self::loadRequest($reqId);
            if (!$r) {
                throw new ApiError(404, 'No se encuentra esa solicitud.', 'not_found');
            }
            if ($r['status'] === 'rejected') {
                return ['request' => self::requestView($r), 'replayed' => true];
            }
            if ($r['status'] !== 'pending') {
                throw new ApiError(409, 'Esta solicitud ya está ' . self::statusLabel($r['status']) . '.', 'not_pending', ['status' => $r['status']]);
            }
            self::release($r, 'rejected', $cafeId, $reason ?: 'Rechazado en barra');
            return ['request' => self::requestView(self::loadRequest($reqId)), 'replayed' => false];
        });
    }

    /** Cola de la barra: pendientes + últimas resueltas. */
    public static function queue(): array
    {
        self::expireStale();
        $sel = 'SELECT p.*, u.full_name, u.username, u.group_name FROM payment_requests p JOIN users u ON u.id = p.user_id';
        $pending = DB::all("$sel WHERE p.status = 'pending' ORDER BY p.id ASC");
        $recent = DB::all("$sel WHERE p.status <> 'pending' AND p.created_day = ? ORDER BY COALESCE(p.resolved_at, p.created_at) DESC, p.id DESC LIMIT 15", [Clock::today()]);
        return [
            'version'     => self::queueVersion(),
            'server_time' => Clock::now(),
            'pending'     => array_map([self::class, 'requestView'], $pending),
            'recent'      => array_map([self::class, 'requestView'], $recent),
        ];
    }

    /** Resumen de caja de un día (local). */
    public static function daySummary(string $day): array
    {
        $paid = DB::one("SELECT COUNT(*) AS n, COALESCE(SUM(-amount), 0) AS g FROM transactions WHERE type = 'payment' AND created_day = ?", [$day]);
        $refunds = DB::one(
            "SELECT COUNT(*) AS n, COALESCE(SUM(r.amount), 0) AS g FROM transactions r JOIN transactions o ON o.id = r.reverses_tx_id
              WHERE r.type = 'reversal' AND o.type = 'payment' AND r.created_day = ?",
            [$day]
        );
        $byStatus = DB::all('SELECT status, COUNT(*) AS n, SUM(amount) AS g FROM payment_requests WHERE created_day = ? GROUP BY status', [$day]);
        $list = DB::all(
            "SELECT t.id, t.amount, t.created_at, t.payment_request_id, u.full_name, u.group_name, c.full_name AS cobrado_por,
                    (SELECT COALESCE(SUM(r.amount), 0) FROM transactions r WHERE r.reverses_tx_id = t.id) AS devuelto
               FROM transactions t JOIN users u ON u.id = t.user_id LEFT JOIN users c ON c.id = t.actor_id
              WHERE t.type = 'payment' AND t.created_day = ? ORDER BY t.id DESC",
            [$day]
        );
        $statusMap = [];
        foreach ($byStatus as $s) {
            $statusMap[$s['status']] = ['n' => (int)$s['n'], 'g' => (int)$s['g']];
        }
        return [
            'day'          => $day,
            'payments'     => (int)$paid['n'],
            'gross_g'      => (int)$paid['g'],
            'refunds'      => (int)$refunds['n'],
            'refunds_g'    => (int)$refunds['g'],
            'net_g'        => (int)$paid['g'] - (int)$refunds['g'],
            'eur_per_g'    => (float)Config::get('EUR_PER_G'),
            'by_status'    => $statusMap,
            'list'         => array_map(fn($r) => [
                'tx_id' => (int)$r['id'], 'amount' => -(int)$r['amount'], 'created_at' => $r['created_at'],
                'full_name' => $r['full_name'], 'group_name' => $r['group_name'], 'cobrado_por' => $r['cobrado_por'],
                'devuelto' => (int)$r['devuelto'],
            ], $list),
        ];
    }

    // ------------------------------------------------------------------
    //  Solicitudes de recarga: el cliente escanea el QR de Jefatura y
    //  pide cuántos Gallarditos compra con el efectivo que lleva. Queda
    //  a la vista de Jefatura al instante, ya con su nombre puesto.
    //  No mueve dinero hasta que Jefatura la confirma (eso crea el
    //  movimiento «recharge» de verdad, con su propia idempotencia).
    // ------------------------------------------------------------------
    private static function bumpRechargeQueue(): void
    {
        DB::run("INSERT INTO meta (k, v) VALUES ('recharge_queue_version', '1')
                 ON CONFLICT(k) DO UPDATE SET v = CAST(v AS INTEGER) + 1");
    }

    public static function rechargeQueueVersion(): int
    {
        return (int)(DB::meta('recharge_queue_version') ?? 0);
    }

    private static function loadRechargeRequest(int $id): ?array
    {
        return DB::one(
            'SELECT r.*, u.full_name, u.username, u.group_name FROM recharge_requests r JOIN users u ON u.id = r.user_id WHERE r.id = ?',
            [$id]
        );
    }

    public static function rechargeRequestView(array $r): array
    {
        return [
            'id'            => (int)$r['id'],
            'user_id'       => (int)$r['user_id'],
            'full_name'     => $r['full_name'] ?? null,
            'username'      => $r['username'] ?? null,
            'group_name'    => $r['group_name'] ?? null,
            'amount'        => (int)$r['amount'],
            'status'        => $r['status'],
            'code'          => $r['code'],
            'created_at'    => $r['created_at'],
            'resolved_at'   => $r['resolved_at'],
            'reject_reason' => $r['reject_reason'],
            'tx_id'         => $r['tx_id'] === null ? null : (int)$r['tx_id'],
        ];
    }

    /** Caduca las solicitudes de recarga pendientes demasiado antiguas (no movían dinero: solo se cierran). */
    public static function expireStaleRecharges(): int
    {
        $limit = Clock::now(-60 * Config::int('RECHARGE_EXPIRY_MIN'));
        return DB::tx(function () use ($limit): int {
            $rows = DB::all("SELECT id, user_id, amount FROM recharge_requests WHERE status = 'pending' AND created_at < ?", [$limit]);
            foreach ($rows as $r) {
                $n = DB::run("UPDATE recharge_requests SET status = 'expired', resolved_at = ? WHERE id = ? AND status = 'pending'", [Clock::now(), $r['id']]);
                if ($n === 1) {
                    Audit::log('recharge_request_expired', [
                        'subject' => (int)$r['user_id'], 'amount' => (int)$r['amount'],
                        'ref_type' => 'recharge_request', 'ref_id' => (int)$r['id'],
                    ]);
                    self::bumpRechargeQueue();
                }
            }
            return count($rows);
        });
    }

    public static function createRechargeRequest(int $userId, int $amount, string $key): array
    {
        self::expireStaleRecharges();
        return DB::tx(function () use ($userId, $amount, $key): array {
            $prev = DB::one('SELECT id FROM recharge_requests WHERE user_id = ? AND idempotency_key = ?', [$userId, $key]);
            if ($prev) {
                return ['request' => self::rechargeRequestView(self::loadRechargeRequest((int)$prev['id'])), 'replayed' => true];
            }
            $pending = DB::one("SELECT id FROM recharge_requests WHERE user_id = ? AND status = 'pending'", [$userId]);
            if ($pending) {
                throw new ApiError(409, 'Ya tienes una solicitud de recarga esperando en Jefatura. Espera a que la atiendan o cancélala.', 'already_pending', ['request_id' => (int)$pending['id']]);
            }
            $code = (string)random_int(100, 999);
            $now = Clock::now();
            $id = DB::insert(
                "INSERT INTO recharge_requests (user_id, amount, status, code, idempotency_key, created_at, created_day)
                 VALUES (?, ?, 'pending', ?, ?, ?, ?)",
                [$userId, $amount, $code, $key, $now, Clock::today()]
            );
            Audit::log('recharge_requested', [
                'actor' => $userId, 'subject' => $userId, 'amount' => $amount,
                'ref_type' => 'recharge_request', 'ref_id' => $id,
            ]);
            self::bumpRechargeQueue();
            return ['request' => self::rechargeRequestView(self::loadRechargeRequest($id)), 'replayed' => false];
        });
    }

    public static function cancelRechargeByUser(int $userId, int $reqId): array
    {
        return DB::tx(function () use ($userId, $reqId): array {
            $r = DB::one('SELECT * FROM recharge_requests WHERE id = ? AND user_id = ?', [$reqId, $userId]);
            if (!$r) {
                throw new ApiError(404, 'No se encuentra esa solicitud.', 'not_found');
            }
            if ($r['status'] === 'pending') {
                $n = DB::run("UPDATE recharge_requests SET status = 'cancelled', resolved_at = ? WHERE id = ? AND status = 'pending'", [Clock::now(), $reqId]);
                if ($n === 1) {
                    Audit::log('recharge_request_cancelled', ['actor' => $userId, 'subject' => $userId, 'ref_type' => 'recharge_request', 'ref_id' => $reqId]);
                    self::bumpRechargeQueue();
                }
            } elseif ($r['status'] !== 'cancelled') {
                throw new ApiError(409, 'Esa solicitud ya no se puede cancelar (estado: ' . self::statusLabel($r['status']) . ').', 'not_pending');
            }
            return self::rechargeRequestView(self::loadRechargeRequest($reqId));
        });
    }

    public static function getRechargeForUser(int $userId, int $reqId): array
    {
        self::expireStaleRecharges();
        $r = self::loadRechargeRequest($reqId);
        if (!$r || (int)$r['user_id'] !== $userId) {
            throw new ApiError(404, 'No se encuentra esa solicitud.', 'not_found');
        }
        return self::rechargeRequestView($r);
    }

    public static function pendingRechargeForUser(int $userId): ?array
    {
        self::expireStaleRecharges();
        $r = DB::one("SELECT id FROM recharge_requests WHERE user_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$userId]);
        return $r ? self::rechargeRequestView(self::loadRechargeRequest((int)$r['id'])) : null;
    }

    /** Cola de Jefatura: solicitudes de recarga pendientes + últimas resueltas de hoy. */
    public static function rechargeQueue(): array
    {
        self::expireStaleRecharges();
        $sel = 'SELECT r.*, u.full_name, u.username, u.group_name FROM recharge_requests r JOIN users u ON u.id = r.user_id';
        $pending = DB::all("$sel WHERE r.status = 'pending' ORDER BY r.id ASC");
        $recent = DB::all("$sel WHERE r.status <> 'pending' AND r.created_day = ? ORDER BY COALESCE(r.resolved_at, r.created_at) DESC, r.id DESC LIMIT 15", [Clock::today()]);
        return [
            'version'     => self::rechargeQueueVersion(),
            'server_time' => Clock::now(),
            'pending'     => array_map([self::class, 'rechargeRequestView'], $pending),
            'recent'      => array_map([self::class, 'rechargeRequestView'], $recent),
        ];
    }

    public static function rejectRechargeRequest(int $reqId, int $adminId, ?string $reason): array
    {
        self::expireStaleRecharges();
        return DB::tx(function () use ($reqId, $adminId, $reason): array {
            $r = self::loadRechargeRequest($reqId);
            if (!$r) {
                throw new ApiError(404, 'No se encuentra esa solicitud.', 'not_found');
            }
            if ($r['status'] === 'rejected') {
                return ['request' => self::rechargeRequestView($r), 'replayed' => true];
            }
            if ($r['status'] !== 'pending') {
                throw new ApiError(409, 'Esta solicitud ya está ' . self::statusLabel($r['status']) . '.', 'not_pending', ['status' => $r['status']]);
            }
            $n = DB::run(
                "UPDATE recharge_requests SET status = 'rejected', resolved_at = ?, resolved_by = ?, reject_reason = ? WHERE id = ? AND status = 'pending'",
                [Clock::now(), $adminId, $reason, $reqId]
            );
            if ($n !== 1) {
                throw new ApiError(409, 'La solicitud cambió mientras se rechazaba. Inténtalo de nuevo.', 'conflict');
            }
            Audit::log('recharge_request_rejected', [
                'actor' => $adminId, 'subject' => (int)$r['user_id'], 'amount' => (int)$r['amount'],
                'ref_type' => 'recharge_request', 'ref_id' => $reqId,
                'details' => $reason ? ['motivo' => $reason] : null,
            ]);
            self::bumpRechargeQueue();
            return ['request' => self::rechargeRequestView(self::loadRechargeRequest($reqId)), 'replayed' => false];
        });
    }

    /**
     * Confirma una solicitud de recarga: aplica la recarga real (un
     * movimiento en «transactions», con su propia clave de idempotencia
     * ligada a la solicitud) y deja la solicitud enlazada a ese
     * movimiento. Jefatura puede ajustar el importe antes de confirmar
     * (p. ej. si el efectivo recibido no coincidía con lo pedido).
     */
    public static function confirmRechargeRequest(int $reqId, int $adminId, ?int $overrideAmount, ?string $note): array
    {
        self::expireStaleRecharges();
        return DB::tx(function () use ($reqId, $adminId, $overrideAmount, $note): array {
            $r = self::loadRechargeRequest($reqId);
            if (!$r) {
                throw new ApiError(404, 'No se encuentra esa solicitud.', 'not_found');
            }
            if ($r['status'] === 'confirmed') {
                return ['request' => self::rechargeRequestView($r), 'account' => self::account((int)$r['user_id']), 'replayed' => true];
            }
            if ($r['status'] !== 'pending') {
                throw new ApiError(409, 'Esta solicitud ya está ' . self::statusLabel($r['status']) . '.', 'not_pending', ['status' => $r['status']]);
            }
            $amount = $overrideAmount ?? (int)$r['amount'];
            $max = Config::int('MAX_RECHARGE_G');
            if ($amount < 1 || $amount > $max) {
                throw new ApiError(422, "El máximo por recarga es de $max Gallarditos.", 'validation');
            }
            // Clave propia y determinista: aunque Jefatura confirme dos veces (doble toque, reintento), no se recarga dos veces.
            $res = self::recharge((int)$r['user_id'], $amount, $adminId, 'solrec-' . $reqId, $note);
            $n = DB::run(
                "UPDATE recharge_requests SET status = 'confirmed', resolved_at = ?, resolved_by = ?, tx_id = ? WHERE id = ? AND status = 'pending'",
                [Clock::now(), $adminId, $res['tx']['id'], $reqId]
            );
            if ($n !== 1 && !$res['replayed']) {
                throw new ApiError(409, 'La solicitud cambió mientras se confirmaba. Inténtalo de nuevo.', 'conflict');
            }
            self::bumpRechargeQueue();
            return ['request' => self::rechargeRequestView(self::loadRechargeRequest($reqId)), 'account' => $res['account'], 'replayed' => false];
        });
    }

    // ------------------------------------------------------------------
    //  Administración: recargas y reversiones
    // ------------------------------------------------------------------
    public static function recharge(int $userId, int $amount, int $adminId, string $key, ?string $note): array
    {
        return DB::tx(function () use ($userId, $amount, $adminId, $key, $note): array {
            $prev = DB::one('SELECT * FROM transactions WHERE idempotency_key = ?', [$key]);
            if ($prev) {
                if ((int)$prev['user_id'] !== $userId || $prev['type'] !== 'recharge') {
                    throw new ApiError(409, 'Clave de operación repetida.', 'idem_mismatch');
                }
                return ['tx' => self::txView($prev), 'replayed' => true, 'account' => self::account($userId)];
            }
            $u = DB::one('SELECT role, status FROM users WHERE id = ?', [$userId]);
            if (!$u || $u['role'] !== 'user') {
                throw new ApiError(422, 'Solo se pueden recargar cuentas de clientes.', 'not_customer');
            }
            if ($u['status'] === 'disabled') {
                throw new ApiError(422, 'La cuenta está desactivada: actívala antes de recargar.', 'disabled');
            }
            $now = Clock::now();
            DB::run('UPDATE accounts SET balance = balance + ?, updated_at = ? WHERE user_id = ?', [$amount, $now, $userId]);
            $after = (int)DB::val('SELECT balance FROM accounts WHERE user_id = ?', [$userId]);
            $txId = DB::insert(
                "INSERT INTO transactions (user_id, type, amount, balance_after, actor_id, idempotency_key, note, created_at, created_day)
                 VALUES (?, 'recharge', ?, ?, ?, ?, ?, ?, ?)",
                [$userId, $amount, $after, $adminId, $key, $note, $now, Clock::today()]
            );
            Audit::log('recharge', [
                'actor' => $adminId, 'subject' => $userId, 'amount' => $amount, 'ref_type' => 'transaction', 'ref_id' => $txId,
                'details' => ['euros' => $amount * (float)Config::get('EUR_PER_G'), 'saldo_despues' => $after, 'nota' => $note],
            ]);
            return ['tx' => self::txView(DB::one('SELECT * FROM transactions WHERE id = ?', [$txId])), 'replayed' => false, 'account' => self::account($userId)];
        });
    }

    /**
     * Revierte (total o parcialmente) un movimiento: devuelve un pago o
     * anula una recarga. El original no se toca: se añade un movimiento
     * «reversal» enlazado, y queda en la auditoría con su motivo.
     */
    public static function reverse(int $txId, ?int $amount, int $adminId, string $reason, string $key): array
    {
        return DB::tx(function () use ($txId, $amount, $adminId, $reason, $key): array {
            $prev = DB::one('SELECT * FROM transactions WHERE idempotency_key = ?', [$key]);
            if ($prev) {
                if ((int)$prev['reverses_tx_id'] !== $txId) {
                    throw new ApiError(409, 'Clave de operación repetida.', 'idem_mismatch');
                }
                return ['tx' => self::txView($prev), 'replayed' => true];
            }
            $o = DB::one('SELECT * FROM transactions WHERE id = ?', [$txId]);
            if (!$o) {
                throw new ApiError(404, 'No existe ese movimiento.', 'not_found');
            }
            if ($o['type'] === 'reversal') {
                throw new ApiError(422, 'Una reversión no se puede revertir. Si hace falta, haz una recarga o un nuevo cobro.', 'not_reversible');
            }
            $orig = abs((int)$o['amount']);
            $done = (int)DB::val('SELECT COALESCE(SUM(ABS(amount)), 0) FROM transactions WHERE reverses_tx_id = ?', [$txId]);
            $remaining = $orig - $done;
            if ($remaining <= 0) {
                throw new ApiError(409, 'Este movimiento ya está revertido por completo.', 'already_reversed');
            }
            $amount ??= $remaining;
            if ($amount < 1 || $amount > $remaining) {
                throw new ApiError(422, "Solo se pueden revertir hasta $remaining Gallarditos de este movimiento.", 'validation');
            }
            $uid = (int)$o['user_id'];
            $now = Clock::now();
            $today = Clock::today();
            if ($o['type'] === 'payment') {
                // Devolución al cliente: entra saldo y, si el pago fue hoy, deja de contar en el límite diario.
                $signed = $amount;
                DB::run(
                    'UPDATE accounts SET balance = balance + :a,
                            spent_day = CASE WHEN spent_date = :t AND :od = :t THEN MAX(spent_day - :a, 0) ELSE spent_day END,
                            updated_at = :now
                      WHERE user_id = :u',
                    ['a' => $amount, 't' => $today, 'od' => $o['created_day'], 'now' => $now, 'u' => $uid]
                );
            } else {
                // Anulación de una recarga: solo si el saldo disponible lo permite.
                $signed = -$amount;
                $n = DB::run('UPDATE accounts SET balance = balance - :a, updated_at = :now WHERE user_id = :u AND balance - held >= :a', ['a' => $amount, 'now' => $now, 'u' => $uid]);
                if ($n !== 1) {
                    $acc = self::account($uid);
                    throw new ApiError(422, "No se puede anular: el usuario solo tiene {$acc['available']} Gallarditos disponibles (ya gastó parte de esa recarga).", 'insufficient_funds');
                }
            }
            $after = (int)DB::val('SELECT balance FROM accounts WHERE user_id = ?', [$uid]);
            $newId = DB::insert(
                "INSERT INTO transactions (user_id, type, amount, balance_after, payment_request_id, reverses_tx_id, actor_id, idempotency_key, note, created_at, created_day)
                 VALUES (?, 'reversal', ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$uid, $signed, $after, $o['payment_request_id'], $txId, $adminId, $key, $reason, $now, $today]
            );
            if ($o['type'] === 'payment' && $o['payment_request_id'] !== null && $amount === $remaining) {
                DB::run("UPDATE payment_requests SET status = 'reversed' WHERE id = ? AND status = 'confirmed'", [$o['payment_request_id']]);
                self::bumpQueue();
            }
            Audit::log('reversal', [
                'actor' => $adminId, 'subject' => $uid, 'amount' => $signed, 'ref_type' => 'transaction', 'ref_id' => $newId,
                'details' => ['revierte' => $txId, 'tipo_original' => $o['type'], 'motivo' => $reason, 'parcial' => $amount < $orig, 'saldo_despues' => $after],
            ]);
            return ['tx' => self::txView(DB::one('SELECT * FROM transactions WHERE id = ?', [$newId])), 'replayed' => false];
        });
    }

    public static function txView(array $t): array
    {
        return [
            'id'                 => (int)$t['id'],
            'user_id'            => (int)$t['user_id'],
            'type'               => $t['type'],
            'amount'             => (int)$t['amount'],
            'balance_after'      => (int)$t['balance_after'],
            'payment_request_id' => $t['payment_request_id'] === null ? null : (int)$t['payment_request_id'],
            'reverses_tx_id'     => $t['reverses_tx_id'] === null ? null : (int)$t['reverses_tx_id'],
            'note'               => $t['note'],
            'created_at'         => $t['created_at'],
            'full_name'          => $t['full_name'] ?? null,
            'actor_name'         => $t['actor_name'] ?? null,
            'reversed'           => isset($t['reversed']) ? (int)$t['reversed'] : null,
        ];
    }

    /** Historial de un cliente: movimientos + pagos no completados. */
    public static function history(int $userId, int $limit = 50, int $offset = 0): array
    {
        $tx = DB::all(
            'SELECT t.*, a.full_name AS actor_name FROM transactions t LEFT JOIN users a ON a.id = t.actor_id
              WHERE t.user_id = ? ORDER BY t.id DESC LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        );
        $other = DB::all(
            "SELECT * FROM payment_requests WHERE user_id = ? AND status IN ('rejected','cancelled','expired') ORDER BY id DESC LIMIT 10",
            [$userId]
        );
        return [
            'movements' => array_map([self::class, 'txView'], $tx),
            'not_completed' => array_map([self::class, 'requestView'], $other),
        ];
    }

    public static function statusLabel(string $s): string
    {
        return [
            'pending' => 'pendiente', 'confirmed' => 'confirmada', 'rejected' => 'rechazada',
            'cancelled' => 'cancelada', 'expired' => 'caducada', 'reversed' => 'devuelta',
        ][$s] ?? $s;
    }

    /** Comprueba que cada saldo coincide con la suma de sus movimientos. */
    public static function verifyBalances(): array
    {
        $bad = DB::all(
            'SELECT a.user_id, a.balance, COALESCE((SELECT SUM(amount) FROM transactions t WHERE t.user_id = a.user_id), 0) AS ledger,
                    a.held, COALESCE((SELECT SUM(amount) FROM payment_requests p WHERE p.user_id = a.user_id AND p.status = \'pending\'), 0) AS pending
               FROM accounts a'
        );
        $out = [];
        foreach ($bad as $b) {
            if ((int)$b['balance'] !== (int)$b['ledger'] || (int)$b['held'] !== (int)$b['pending']) {
                $out[] = array_map('intval', $b);
            }
        }
        return ['ok' => !$out, 'mismatches' => $out];
    }
}
