<?php
declare(strict_types=1);

namespace Sociverso\Core\Storage;

use PDO;

final class Database {
    private static ?PDO $pdo = null;

    public static function pdo(): PDO {
        if (self::$pdo) return self::$pdo;
        $cfg = \Sociverso\Core\config();
        $path = $cfg['db_path'];
        $dir = dirname($path);
        if (!is_dir($dir)) mkdir($dir, 0777, true);
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000;');
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA journal_mode = WAL;');
        self::$pdo = $pdo;
        return $pdo;
    }

    public static function migrate(): void {
        $pdo = self::pdo();
        $lockPath = (\Sociverso\Core\config()['db_path'] ?? ':memory:') . '.migrate.lock';
        $lockFp = @fopen($lockPath, 'c');
        if ($lockFp) { @flock($lockFp, LOCK_EX); }
        try {
        $attempts = 0;
        while (true) {
            try {
                $pdo->exec('CREATE TABLE IF NOT EXISTS migrations (id TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
                $dir = dirname(__DIR__, 2) . '/Database/migrations';
                $files = glob($dir . '/*.sql') ?: [];
                sort($files);
                $appliedNow = [];
                foreach ($files as $file) {
                    $id = basename($file);
                    $stmt = $pdo->prepare('SELECT 1 FROM migrations WHERE id = ?');
                    $stmt->execute([$id]);
                    if ($stmt->fetch()) continue;
                    $sql = file_get_contents($file);
                    $pdo->beginTransaction();
                    try {
                        $pdo->exec($sql);
                        $ins = $pdo->prepare('INSERT INTO migrations(id, applied_at) VALUES(?, ?)');
                        $ins->execute([$id, gmdate('Y-m-d\TH:i:s\Z')]);
                        $pdo->commit();
                        $appliedNow[] = $id;
                    } catch (\Throwable $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        $msg = $e->getMessage();
                        // concurrent migration: another process applied it
                        if (stripos($msg,'UNIQUE') !== false || stripos($msg,'already exists') !== false) { continue; }
                        throw $e;
                    }
                }
                self::ensureSchemaPatches($pdo, $appliedNow);
                if ($lockFp) { @flock($lockFp, LOCK_UN); @fclose($lockFp); }
                return;
            } catch (\Throwable $e) {
                $msg = $e->getMessage();
                $attempts++;
                if ($attempts < 3 && (stripos($msg,'locked') !== false || stripos($msg,'busy') !== false)) {
                    usleep(100000 * $attempts);
                    continue;
                }
                if ($lockFp) { @flock($lockFp, LOCK_UN); @fclose($lockFp); }
                throw $e;
            }
        }
        } catch (\Throwable $e) {
            if ($lockFp) { @flock($lockFp, LOCK_UN); @fclose($lockFp); }
            throw $e;
        }
    }

    private static function ensureSchemaPatches(PDO $pdo, array $appliedNow = []): void {
        // Additive columns for existing installs (idempotent).
        $cols = $pdo->query("PRAGMA table_info(users)")->fetchAll();
        $names = array_map(fn($r) => $r['name'] ?? '', $cols);
        $add = [];
        if (!in_array('status', $names, true)) $add[] = "ALTER TABLE users ADD COLUMN status TEXT NOT NULL DEFAULT 'active'";
        if (!in_array('suspended_at', $names, true)) $add[] = "ALTER TABLE users ADD COLUMN suspended_at TEXT";
        if (!in_array('suspension_reason', $names, true)) $add[] = "ALTER TABLE users ADD COLUMN suspension_reason TEXT";
        foreach ($add as $sql) {
            try { $pdo->exec($sql); } catch (\Throwable $e) {
                $msg = $e->getMessage();
                if (stripos($msg,'duplicate column') !== false || stripos($msg,'already exists') !== false) continue;
                if (stripos($msg,'locked') !== false || stripos($msg,'busy') !== false) throw $e; // let outer retry handle
                throw $e;
            }
        }

        // Ensure instance_config row exists.
        try { $pdo->exec("INSERT OR IGNORE INTO instance_config(id, configured) VALUES(1, 0)"); } catch (\Throwable $e) {
            // concurrent init: safe to ignore if row/table already exists
            if (stripos($e->getMessage(),'locked') === false && stripos($e->getMessage(),'busy') === false) throw $e;
        }

        // Legacy compatibility: only when upgrading an existing install to the admin/setup schema.
        // If 003_admin_setup.sql was just applied now and users already exist, mark as configured and assign owner.
        $cfg = $pdo->query("SELECT configured, configured_at FROM instance_config WHERE id=1")->fetch();
        $justAppliedAdmin = in_array('003_admin_setup.sql', $appliedNow, true);
        if ($justAppliedAdmin && $cfg && (int)$cfg['configured'] === 0) {
            $count = (int)($pdo->query("SELECT COUNT(*) c FROM users")->fetch()['c'] ?? 0);
            if ($count > 0) {
                $now = gmdate('Y-m-d\TH:i:s\Z');
                $admin = $pdo->query("SELECT id FROM users ORDER BY created_at ASC LIMIT 1")->fetch();
                $stmt = $pdo->prepare("UPDATE instance_config SET configured=1, configured_at=?, configured_by_user_id=?, instance_name=COALESCE(instance_name,'Sociverso'), instance_domain=COALESCE(instance_domain,''), base_url=COALESCE(base_url,''), default_language=COALESCE(default_language,'pt-BR'), timezone=COALESCE(timezone,'UTC'), setup_locked_at=?, updated_at=? WHERE id=1 AND configured=0");
                $stmt->execute([$now, $admin['id'] ?? null, $now, $now]);
                if ($admin && isset($admin['id'])) {
                    $stmt2 = $pdo->prepare("INSERT OR IGNORE INTO user_roles(user_id, role, granted_by, granted_at) VALUES(?, 'owner', ?, ?)");
                    $stmt2->execute([$admin['id'], $admin['id'], $now]);
                }
            }
        }
    }
}
