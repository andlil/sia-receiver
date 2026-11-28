<?php
declare(strict_types=1);

/** Thin PDO/SQLite wrapper with automatic schema migration. */
final class Db
{
    private static ?PDO $pdo = null;

    public static function get(): PDO
    {
        if (self::$pdo === null) {
            $path = $GLOBALS['APP_CONFIG']['db_path'];
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $pdo = new PDO('sqlite:' . $path);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA foreign_keys = ON');
            self::migrate($pdo);
            self::$pdo = $pdo;
        }
        return self::$pdo;
    }

    public static function reset(): void
    {
        self::$pdo = null;
    }

    public static function q(string $sql, array $params = []): PDOStatement
    {
        $st = self::get()->prepare($sql);
        $st->execute($params);
        return $st;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::q($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::q($sql, $params)->fetchAll();
    }

    public static function val(string $sql, array $params = []): mixed
    {
        $v = self::q($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(',', $cols),
            implode(',', array_fill(0, count($cols), '?'))
        );
        self::q($sql, array_values($row));
        return (int) self::get()->lastInsertId();
    }

    public static function update(string $table, int $id, array $row): void
    {
        $set = implode(',', array_map(static fn($c) => "$c = ?", array_keys($row)));
        self::q("UPDATE $table SET $set WHERE id = ?", [...array_values($row), $id]);
    }

    /**
     * Creates the schema. Version 1 is the baseline of release 1.0; later changes
     * are added as "if ($version < 2) { ... }" steps that end with the new user_version.
     */
    private static function migrate(PDO $pdo): void
    {
        $version = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
        if ($version < 1) {
            $pdo->exec(<<<'SQL'
                BEGIN;
                CREATE TABLE settings (
                    key   TEXT PRIMARY KEY,
                    value TEXT NOT NULL
                );
                CREATE TABLE transmitters (
                    id                  INTEGER PRIMARY KEY,
                    name                TEXT NOT NULL,
                    account             TEXT NOT NULL UNIQUE,
                    enabled             INTEGER NOT NULL DEFAULT 1,
                    profile             TEXT NOT NULL DEFAULT 'generic',
                    key_format          TEXT NOT NULL DEFAULT 'none',
                    enc_key             TEXT NOT NULL DEFAULT '',
                    require_encryption  INTEGER NOT NULL DEFAULT 0,
                    supervision_seconds INTEGER NOT NULL DEFAULT 0,
                    supervision_state   TEXT NOT NULL DEFAULT 'unknown',
                    last_seen           INTEGER,
                    last_ip             TEXT,
                    last_seq            TEXT,
                    last_hash           TEXT,
                    code_overrides      TEXT NOT NULL DEFAULT '',
                    notes               TEXT NOT NULL DEFAULT '',
                    created_at          INTEGER NOT NULL
                );
                CREATE TABLE sections (
                    id             INTEGER PRIMARY KEY,
                    transmitter_id INTEGER NOT NULL REFERENCES transmitters(id) ON DELETE CASCADE,
                    kind           TEXT NOT NULL,
                    number         INTEGER NOT NULL,
                    name           TEXT NOT NULL,
                    UNIQUE (transmitter_id, kind, number)
                );
                CREATE TABLE rules (
                    id             INTEGER PRIMARY KEY,
                    name           TEXT NOT NULL,
                    transmitter_id INTEGER REFERENCES transmitters(id) ON DELETE CASCADE,
                    enabled        INTEGER NOT NULL DEFAULT 1,
                    codes          TEXT NOT NULL DEFAULT '*',
                    areas          TEXT NOT NULL DEFAULT '',
                    zones          TEXT NOT NULL DEFAULT '',
                    action_type    TEXT NOT NULL,
                    params         TEXT NOT NULL DEFAULT '{}',
                    title_tpl      TEXT NOT NULL DEFAULT '',
                    body_tpl       TEXT NOT NULL DEFAULT '',
                    created_at     INTEGER NOT NULL
                );
                CREATE TABLE events (
                    id             INTEGER PRIMARY KEY,
                    received_at    INTEGER NOT NULL,
                    transmitter_id INTEGER REFERENCES transmitters(id) ON DELETE SET NULL,
                    account        TEXT NOT NULL DEFAULT '',
                    protocol       TEXT NOT NULL,
                    encrypted      INTEGER NOT NULL DEFAULT 0,
                    seq            TEXT NOT NULL DEFAULT '',
                    receiver_no    TEXT NOT NULL DEFAULT '',
                    line_no        TEXT NOT NULL DEFAULT '',
                    code           TEXT NOT NULL DEFAULT '',
                    area           INTEGER,
                    address        INTEGER,
                    addr_type      TEXT NOT NULL DEFAULT '',
                    user_no        INTEGER,
                    text           TEXT NOT NULL DEFAULT '',
                    description    TEXT NOT NULL DEFAULT '',
                    category       TEXT NOT NULL DEFAULT 'info',
                    extended       TEXT NOT NULL DEFAULT '[]',
                    event_time     INTEGER,
                    raw            TEXT NOT NULL DEFAULT '',
                    remote_ip      TEXT NOT NULL DEFAULT '',
                    transport      TEXT NOT NULL DEFAULT '',
                    response       TEXT NOT NULL DEFAULT '',
                    error          TEXT NOT NULL DEFAULT ''
                );
                CREATE INDEX events_received ON events(received_at);
                CREATE INDEX events_tx ON events(transmitter_id, id);
                CREATE TABLE notifications (
                    id           INTEGER PRIMARY KEY,
                    event_id     INTEGER NOT NULL REFERENCES events(id) ON DELETE CASCADE,
                    rule_id      INTEGER REFERENCES rules(id) ON DELETE SET NULL,
                    rule_name    TEXT NOT NULL DEFAULT '',
                    action_type  TEXT NOT NULL,
                    params       TEXT NOT NULL DEFAULT '{}',
                    title        TEXT NOT NULL DEFAULT '',
                    body         TEXT NOT NULL DEFAULT '',
                    status       TEXT NOT NULL DEFAULT 'pending',
                    attempts     INTEGER NOT NULL DEFAULT 0,
                    next_try_at  INTEGER NOT NULL,
                    response     TEXT NOT NULL DEFAULT '',
                    created_at   INTEGER NOT NULL,
                    sent_at      INTEGER
                );
                CREATE INDEX notif_status ON notifications(status, next_try_at);
                CREATE INDEX notif_event ON notifications(event_id);
                PRAGMA user_version = 1;
                COMMIT;
                SQL);
        }
    }
}
