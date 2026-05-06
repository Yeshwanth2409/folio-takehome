<?php

// Migration files must not contain BEGIN or COMMIT statements.
// The runner wraps each file in its own transaction and SQLite
// does not support nested transactions.

function run_migrations(PDO $pdo): array {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS schema_migrations (
            version TEXT PRIMARY KEY,
            applied_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    ");

    $dir = __DIR__ . '/../migrations';
    if (!is_dir($dir)) {
        return [];
    }

    $files = glob($dir . '/*.sql');
    if ($files === false || count($files) === 0) {
        return [];
    }
    sort($files);

    $alreadyApplied = [];
    foreach ($pdo->query('SELECT version FROM schema_migrations') as $row) {
        $alreadyApplied[$row['version']] = true;
    }

    $insert = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
    $newlyApplied = [];

    foreach ($files as $file) {
        $version = basename($file, '.sql');
        if (isset($alreadyApplied[$version])) {
            continue;
        }

        $sql = file_get_contents($file);
        $pdo->beginTransaction();
        try {
            $pdo->exec($sql);
            $insert->execute([$version]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $newlyApplied[] = $version;
    }

    return $newlyApplied;
}
