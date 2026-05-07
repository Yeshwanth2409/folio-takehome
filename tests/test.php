<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/slug.php';
require __DIR__ . '/../lib/timezone.php';

system('php ' . escapeshellarg(__DIR__ . '/../seed.php') . ' > /dev/null', $rc);
if ($rc !== 0) {
    fwrite(STDERR, "seed failed\n");
    exit(1);
}

$pass = 0;
$fail = 0;

function test(string $name, callable $fn): void {
    global $pass, $fail;
    try {
        $fn();
        echo "  [ok] {$name}\n";
        $pass++;
    } catch (Throwable $e) {
        echo "  [FAIL] {$name}: " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assert_true($cond, string $msg = ''): void {
    if (!$cond) {
        throw new RuntimeException($msg !== '' ? $msg : 'expected true');
    }
}

echo "\nRunning tests:\n";

test('seeded share link resolves to the seeded document', function () {
    $stmt = db()->prepare('
        SELECT d.title
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        LIMIT 1
    ');
    $stmt->execute();
    $row = $stmt->fetch();
    assert_true($row !== false, 'expected the seeded share to resolve');
    assert_true($row['title'] === 'Welcome Packet', 'unexpected title: ' . var_export($row['title'], true));
});

test('schema_migrations table exists after seeding', function () {
    $stmt = db()->prepare("
        SELECT name FROM sqlite_master
        WHERE type = 'table' AND name = 'schema_migrations'
    ");
    $stmt->execute();
    $row = $stmt->fetch();
    assert_true($row !== false, 'expected schema_migrations table to exist');
});

test('slugify produces expected kebab-case', function () {
    assert_true(slugify('Welcome Packet') === 'welcome-packet', 'basic two-word');
    assert_true(slugify('Hello, World!') === 'hello-world', 'punctuation collapses');
    assert_true(slugify('Multi   Spaces') === 'multi-spaces', 'multi-space collapses');
    assert_true(slugify('  Leading & Trailing  ') === 'leading-trailing', 'edges trimmed');
    assert_true(slugify('Already-Kebab') === 'already-kebab', 'preserve internal hyphen');
    assert_true(slugify('Hello_World') === 'hello-world', 'underscore becomes hyphen');
    assert_true(slugify('café') === 'caf', 'non-ASCII stripped');
    assert_true(slugify('') === '', 'empty stays empty');
    assert_true(slugify('🎉🎉') === '', 'emoji-only sanitizes to empty');
});

test('unique_slug appends -2 when base is taken', function () {
    db()->exec("
        INSERT INTO documents (title, body, slug, created_by)
        VALUES ('Taken', 'body', 'taken-slug', 1)
    ");
    $result = unique_slug(db(), 'Taken Slug');
    assert_true($result === 'taken-slug-2', 'expected taken-slug-2, got ' . var_export($result, true));
});

test('unique_slug falls back to random when title is unsluggable', function () {
    $result = unique_slug(db(), '🎉');
    assert_true(preg_match('/^[a-f0-9]{6}$/', $result) === 1,
        'expected 6 hex chars, got ' . var_export($result, true));
});

test('seeded document is findable by both slug and integer id', function () {
    $stmt = db()->prepare('SELECT id, slug, title FROM documents WHERE slug = ?');
    $stmt->execute(['welcome-packet']);
    $bySlug = $stmt->fetch();
    assert_true($bySlug !== false, 'expected lookup by slug to find the seeded doc');

    $stmt = db()->prepare('SELECT id, slug, title FROM documents WHERE id = ?');
    $stmt->execute([1]);
    $byId = $stmt->fetch();
    assert_true($byId !== false, 'expected lookup by id to find the seeded doc');
    assert_true($bySlug['id'] === $byId['id'], 'slug and id lookups should resolve to the same doc');
});

test('document with future publish_at is hidden via the visibility query', function () {
    $pdo = db();
    $stmt = $pdo->prepare('
        INSERT INTO documents (title, body, slug, publish_at, created_by)
        VALUES (?, ?, ?, ?, 1)
    ');
    $stmt->execute(['Future Doc', 'body', 'future-doc', '2099-01-01 00:00:00']);
    $docId = (int) $pdo->lastInsertId();

    $token = 'tok-future-' . random_token(2);
    $share = $pdo->prepare('INSERT INTO shares (document_id, token, recipient_email) VALUES (?, ?, ?)');
    $share->execute([$docId, $token, 'r@example.com']);

    $q = $pdo->prepare("
        SELECT CASE WHEN d.publish_at IS NULL OR d.publish_at <= datetime('now')
                    THEN 1 ELSE 0 END AS is_visible
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ");
    $q->execute([$token]);
    $row = $q->fetch();
    assert_true($row !== false, 'expected the share to resolve');
    assert_true((int) $row['is_visible'] === 0,
        'expected is_visible=0 for future date, got ' . var_export($row['is_visible'], true));
});

test('document with past publish_at is visible via the visibility query', function () {
    $pdo = db();
    $stmt = $pdo->prepare('
        INSERT INTO documents (title, body, slug, publish_at, created_by)
        VALUES (?, ?, ?, ?, 1)
    ');
    $stmt->execute(['Past Doc', 'body', 'past-doc', '2000-01-01 00:00:00']);
    $docId = (int) $pdo->lastInsertId();

    $token = 'tok-past-' . random_token(2);
    $share = $pdo->prepare('INSERT INTO shares (document_id, token, recipient_email) VALUES (?, ?, ?)');
    $share->execute([$docId, $token, 'r@example.com']);

    $q = $pdo->prepare("
        SELECT CASE WHEN d.publish_at IS NULL OR d.publish_at <= datetime('now')
                    THEN 1 ELSE 0 END AS is_visible
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ");
    $q->execute([$token]);
    $row = $q->fetch();
    assert_true($row !== false, 'expected the share to resolve');
    assert_true((int) $row['is_visible'] === 1,
        'expected is_visible=1 for past date, got ' . var_export($row['is_visible'], true));
});

test('document with NULL publish_at is visible via the visibility query', function () {
    $pdo = db();
    $tokenStmt = $pdo->query('SELECT token FROM shares WHERE document_id = 1 LIMIT 1');
    $token = $tokenStmt->fetchColumn();
    assert_true($token !== false, 'expected the seeded share token');

    $q = $pdo->prepare("
        SELECT CASE WHEN d.publish_at IS NULL OR d.publish_at <= datetime('now')
                    THEN 1 ELSE 0 END AS is_visible
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ");
    $q->execute([$token]);
    $row = $q->fetch();
    assert_true($row !== false, 'expected the seeded share to resolve');
    assert_true((int) $row['is_visible'] === 1,
        'NULL publish_at should be visible, got ' . var_export($row['is_visible'], true));
});

test('chicago_to_utc converts Central wall-clock to UTC during CDT', function () {
    $result = chicago_to_utc('2026-06-15T14:30');
    assert_true($result === '2026-06-15 19:30:00',
        'expected 2026-06-15 19:30:00 (CDT offset = 5h), got ' . var_export($result, true));
});

test('search by title substring matches existing documents', function () {
    $stmt = db()->prepare("
        SELECT title FROM documents
        WHERE title LIKE ? ESCAPE '\\'
        ORDER BY created_at DESC
    ");
    $stmt->execute(['%' . addcslashes('welcome', '\\%_') . '%']);
    $titles = array_column($stmt->fetchAll(), 'title');
    assert_true(in_array('Welcome Packet', $titles, true),
        'expected match for "welcome", got ' . var_export($titles, true));
});

test('search returns empty when nothing matches', function () {
    $stmt = db()->prepare("
        SELECT title FROM documents
        WHERE title LIKE ? ESCAPE '\\'
    ");
    $stmt->execute(['%' . addcslashes('zzznothing', '\\%_') . '%']);
    $rows = $stmt->fetchAll();
    assert_true(count($rows) === 0,
        'expected zero matches, got ' . count($rows));
});

test('empty q returns all documents (no WHERE clause)', function () {
    $rows = db()->query('SELECT title FROM documents')->fetchAll();
    $titles = array_column($rows, 'title');
    assert_true(count($rows) > 0, 'expected at least one document');
    assert_true(in_array('Welcome Packet', $titles, true),
        'expected the seeded doc in the unfiltered list');
});

test('LIKE metacharacters in search are escaped, not treated as wildcards', function () {
    $pdo = db();
    $pdo->exec("
        INSERT INTO documents (title, body, slug, created_by) VALUES
            ('100% off sale', 'body', 'percent-off-sale', 1),
            ('100abc unrelated', 'body', 'abc-unrelated', 1)
    ");

    $q = '100%';
    $stmt = $pdo->prepare("
        SELECT title FROM documents
        WHERE title LIKE ? ESCAPE '\\'
    ");
    $stmt->execute(['%' . addcslashes($q, '\\%_') . '%']);
    $titles = array_column($stmt->fetchAll(), 'title');

    assert_true(in_array('100% off sale', $titles, true),
        'expected literal "100%" to match its title');
    assert_true(!in_array('100abc unrelated', $titles, true),
        'should NOT match "100abc unrelated" — % was treated as wildcard');
});

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
