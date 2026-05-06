<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/slug.php';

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

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
