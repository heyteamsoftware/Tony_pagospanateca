-- =====================================================================
--  Pagos Panateca · moneda interna «Gallardito» (1 G = 0,50 €)
--  Esquema SQLite (modo WAL). Todas las cantidades son ENTEROS de
--  Gallarditos: nunca se usan decimales para el dinero.
--  Las fechas *_at se guardan en UTC ('AAAA-MM-DD hh:mm:ss');
--  las columnas *_day son el día LOCAL (Atlantic/Canary) para los
--  límites diarios y los resúmenes de caja.
-- =====================================================================

PRAGMA foreign_keys = ON;

-- Ajustes internos: versión del esquema, cabeza de la cadena de
-- auditoría, contador de cambios de la cola, última copia, etc.
CREATE TABLE IF NOT EXISTS meta (
  k TEXT PRIMARY KEY,
  v TEXT
);

-- Usuarios de los tres roles.
--   admin = Administración (Jefatura)   cafe = barra   user = cliente
-- secret_hash guarda el PIN (user) o la contraseña (admin/cafe) con
-- Argon2id sobre un HMAC con «pimienta» que vive fuera de la base.
CREATE TABLE IF NOT EXISTS users (
  id                 INTEGER PRIMARY KEY AUTOINCREMENT,
  role               TEXT    NOT NULL CHECK (role IN ('admin','cafe','user')),
  status             TEXT    NOT NULL DEFAULT 'active'
                             CHECK (status IN ('pending','active','disabled')),
  username           TEXT    NOT NULL UNIQUE COLLATE NOCASE,
  email              TEXT    UNIQUE COLLATE NOCASE,
  full_name          TEXT    NOT NULL,
  group_name         TEXT,
  secret_hash        TEXT    NOT NULL,
  must_change_secret INTEGER NOT NULL DEFAULT 0,
  failed_attempts    INTEGER NOT NULL DEFAULT 0,   -- fallos dentro de la ventana actual
  first_failed_at    TEXT,                         -- inicio de la ventana de 1 h
  locked_until       TEXT,                         -- bloqueo temporal
  daily_limit        INTEGER CHECK (daily_limit IS NULL OR daily_limit >= 0),
  created_at         TEXT    NOT NULL,
  updated_at         TEXT    NOT NULL,
  last_login_at      TEXT
);

-- Saldo de cada cliente. «held» es lo retenido por solicitudes de pago
-- pendientes; el saldo disponible es balance - held.
-- spent_day/spent_date llevan lo gastado (confirmado) en el día local.
CREATE TABLE IF NOT EXISTS accounts (
  user_id    INTEGER PRIMARY KEY REFERENCES users(id),
  balance    INTEGER NOT NULL DEFAULT 0 CHECK (balance >= 0),
  held       INTEGER NOT NULL DEFAULT 0 CHECK (held >= 0 AND held <= balance),
  spent_day  INTEGER NOT NULL DEFAULT 0 CHECK (spent_day >= 0),
  spent_date TEXT,
  updated_at TEXT    NOT NULL
);

-- Libro de movimientos de dinero. INMUTABLE (ver disparadores).
--   recharge  (+)  recarga en Jefatura tras recibir efectivo
--   payment   (-)  pago confirmado en barra
--   reversal  (±)  devolución / reversión de un movimiento anterior
CREATE TABLE IF NOT EXISTS transactions (
  id                 INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id            INTEGER NOT NULL REFERENCES users(id),
  type               TEXT    NOT NULL CHECK (type IN ('recharge','payment','reversal')),
  amount             INTEGER NOT NULL CHECK (amount <> 0),
  balance_after      INTEGER NOT NULL CHECK (balance_after >= 0),
  payment_request_id INTEGER REFERENCES payment_requests(id),
  reverses_tx_id     INTEGER REFERENCES transactions(id),
  actor_id           INTEGER REFERENCES users(id),
  idempotency_key    TEXT    UNIQUE,
  note               TEXT,
  created_at         TEXT    NOT NULL,
  created_day        TEXT    NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_tx_user     ON transactions (user_id, id);
CREATE INDEX IF NOT EXISTS ix_tx_day      ON transactions (created_day, type);
CREATE INDEX IF NOT EXISTS ix_tx_reverses ON transactions (reverses_tx_id);

-- Solicitudes de pago enviadas desde el móvil a la barra.
-- La pareja (user_id, idempotency_key) es única: si el móvil reintenta
-- tras un corte, se devuelve la misma solicitud y no se duplica.
CREATE TABLE IF NOT EXISTS payment_requests (
  id              INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id         INTEGER NOT NULL REFERENCES users(id),
  amount          INTEGER NOT NULL CHECK (amount > 0),
  status          TEXT    NOT NULL
                  CHECK (status IN ('pending','confirmed','rejected','cancelled','expired','reversed')),
  code            TEXT    NOT NULL,                 -- 3 cifras para cotejar en barra
  idempotency_key TEXT    NOT NULL,
  note            TEXT,
  created_at      TEXT    NOT NULL,
  created_day     TEXT    NOT NULL,
  resolved_at     TEXT,
  resolved_by     INTEGER REFERENCES users(id),
  reject_reason   TEXT,
  tx_id           INTEGER REFERENCES transactions(id),
  UNIQUE (user_id, idempotency_key)
);
CREATE INDEX IF NOT EXISTS ix_pr_status ON payment_requests (status, id);
CREATE INDEX IF NOT EXISTS ix_pr_user   ON payment_requests (user_id, id);
CREATE INDEX IF NOT EXISTS ix_pr_day    ON payment_requests (created_day, status);

-- Solicitudes de recarga: el cliente escanea el QR de Jefatura (con su
-- sesión ya abierta), pide cuántos Gallarditos compra con el efectivo
-- que lleva, y queda a la vista de Jefatura al instante, con su nombre
-- ya puesto: no hace falta buscarlo. Confirmarla aplica la recarga real
-- (un movimiento en «transactions», ver Ledger::confirmRecharge);
-- rechazarla, cancelarla o que caduque no mueve dinero.
CREATE TABLE IF NOT EXISTS recharge_requests (
  id              INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id         INTEGER NOT NULL REFERENCES users(id),
  amount          INTEGER NOT NULL CHECK (amount > 0),
  status          TEXT    NOT NULL
                  CHECK (status IN ('pending','confirmed','rejected','cancelled','expired')),
  code            TEXT    NOT NULL,                 -- 3 cifras para cotejar en Jefatura
  idempotency_key TEXT    NOT NULL,
  created_at      TEXT    NOT NULL,
  created_day     TEXT    NOT NULL,
  resolved_at     TEXT,
  resolved_by     INTEGER REFERENCES users(id),
  reject_reason   TEXT,
  tx_id           INTEGER REFERENCES transactions(id),
  UNIQUE (user_id, idempotency_key)
);
CREATE INDEX IF NOT EXISTS ix_rr_status ON recharge_requests (status, id);
CREATE INDEX IF NOT EXISTS ix_rr_user   ON recharge_requests (user_id, id);
CREATE INDEX IF NOT EXISTS ix_rr_day    ON recharge_requests (created_day, status);

-- Registro de auditoría encadenado: cada fila guarda el hash SHA-256 de
-- la anterior, así que cualquier manipulación rompe la cadena.
-- INMUTABLE (ver disparadores).
CREATE TABLE IF NOT EXISTS audit_log (
  id              INTEGER PRIMARY KEY AUTOINCREMENT,
  created_at      TEXT    NOT NULL,
  event           TEXT    NOT NULL,
  actor_id        INTEGER,
  subject_user_id INTEGER,
  amount          INTEGER,
  ref_type        TEXT,
  ref_id          INTEGER,
  ip              TEXT,
  details         TEXT,
  prev_hash       TEXT    NOT NULL,
  hash            TEXT    NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_audit_subject ON audit_log (subject_user_id, id);
CREATE INDEX IF NOT EXISTS ix_audit_actor   ON audit_log (actor_id, id);
CREATE INDEX IF NOT EXISTS ix_audit_event   ON audit_log (event, id);

-- Intentos de acceso (para el bloqueo por IP y la consulta en auditoría).
CREATE TABLE IF NOT EXISTS login_attempts (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id    INTEGER,
  login      TEXT,
  ip         TEXT,
  success    INTEGER NOT NULL,
  created_at TEXT    NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_la_ip   ON login_attempts (ip, created_at);
CREATE INDEX IF NOT EXISTS ix_la_user ON login_attempts (user_id, created_at);

-- Sesiones propias (no se usan las sesiones de PHP, que el servidor
-- comparte con otras apps y borra a los 24 minutos).
-- Solo se guarda el SHA-256 del token, nunca el token.
CREATE TABLE IF NOT EXISTS sessions (
  id           INTEGER PRIMARY KEY AUTOINCREMENT,
  token_hash   TEXT    NOT NULL UNIQUE,
  user_id      INTEGER NOT NULL REFERENCES users(id),
  csrf         TEXT    NOT NULL,
  created_at   TEXT    NOT NULL,
  expires_at   TEXT    NOT NULL,
  last_seen_at TEXT    NOT NULL,
  ip           TEXT,
  user_agent   TEXT,
  revoked      INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS ix_sessions_user ON sessions (user_id);

-- Contador discreto de visitas (sin cookies ni datos personales).
CREATE TABLE IF NOT EXISTS visits (
  day   TEXT PRIMARY KEY,
  count INTEGER NOT NULL DEFAULT 0
);

-- ---------------------------------------------------------------------
--  Inmutabilidad: ni la aplicación ni nadie con acceso a la base puede
--  modificar o borrar movimientos o auditoría sin quitar antes estos
--  disparadores (y eso rompería además la cadena de hashes).
-- ---------------------------------------------------------------------
CREATE TRIGGER IF NOT EXISTS transactions_no_update BEFORE UPDATE ON transactions
BEGIN SELECT RAISE(ABORT, 'El libro de movimientos es inmutable'); END;
CREATE TRIGGER IF NOT EXISTS transactions_no_delete BEFORE DELETE ON transactions
BEGIN SELECT RAISE(ABORT, 'El libro de movimientos es inmutable'); END;
CREATE TRIGGER IF NOT EXISTS audit_no_update BEFORE UPDATE ON audit_log
BEGIN SELECT RAISE(ABORT, 'La auditoría es inmutable'); END;
CREATE TRIGGER IF NOT EXISTS audit_no_delete BEFORE DELETE ON audit_log
BEGIN SELECT RAISE(ABORT, 'La auditoría es inmutable'); END;
