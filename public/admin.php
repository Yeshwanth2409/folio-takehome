<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';
require __DIR__ . '/../lib/slug.php';
require __DIR__ . '/../lib/timezone.php';

$staff = current_staff();
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $body = trim($_POST['body'] ?? '');
    $publishAtRaw = $_POST['publish_at'] ?? '';
    $publishAtUtc = null;

    if ($title === '' || $body === '') {
        $error = 'Title and body are required.';
    } else {
        if ($publishAtRaw !== '') {
            $publishAtUtc = chicago_to_utc($publishAtRaw);
            if ($publishAtUtc === null) {
                $error = 'Could not parse the publish time.';
            }
        }

        if ($error === null) {
            $slug = unique_slug(db(), $title);
            $stmt = db()->prepare('
                INSERT INTO documents (title, body, slug, publish_at, created_by)
                VALUES (?, ?, ?, ?, ?)
            ');
            try {
                $stmt->execute([$title, $body, $slug, $publishAtUtc, $staff['id']]);
            } catch (PDOException $e) {
                // Rare race: another insert grabbed the same -N candidate
                // between our SELECT and INSERT. Recompute and retry once.
                if ($e->getCode() === '23000' && strpos($e->getMessage(), 'documents.slug') !== false) {
                    $slug = unique_slug(db(), $title);
                    $stmt->execute([$title, $body, $slug, $publishAtUtc, $staff['id']]);
                } else {
                    throw $e;
                }
            }
            $docId = (int) db()->lastInsertId();

            $details = ['title' => $title, 'slug' => $slug];
            if ($publishAtUtc !== null) {
                $details['publish_at'] = $publishAtUtc;
            }
            audit_log('create', 'document', $docId, $details);

            header('Location: /admin.php?created=' . $slug);
            exit;
        }
    }
}

$q = trim($_GET['q'] ?? '');

$sql = '
    SELECT d.*, s.name AS creator_name
    FROM documents d
    JOIN staff s ON s.id = d.created_by
';
$params = [];

if ($q !== '') {
    $sql .= " WHERE d.title LIKE ? ESCAPE '\\'";
    $params[] = '%' . addcslashes($q, '\\%_') . '%';
}

$sql .= ' ORDER BY d.created_at DESC';

$stmt = db()->prepare($sql);
$stmt->execute($params);
$docs = $stmt->fetchAll();

render_header('Admin', $staff);
?>

<h1 class="page-title">Admin</h1>
<p class="page-subtitle">Create documents and generate share links for recipients.</p>

<?php if (!empty($_GET['created'])): ?>
    <div class="banner banner-success">Document "<?= h($_GET['created']) ?>" created.</div>
<?php endif ?>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<section class="card">
    <h2 class="card-title">New document</h2>
    <form method="post">
        <div class="form-field">
            <label for="title">Title</label>
            <input type="text" id="title" name="title" required>
        </div>
        <div class="form-field">
            <label for="body">Body</label>
            <textarea id="body" name="body" required></textarea>
        </div>
        <div class="form-field">
            <label for="publish_at">Publish at (optional)</label>
            <input type="datetime-local" id="publish_at" name="publish_at">
            <small>Interpreted as Central time. Leave blank to publish immediately.</small>
        </div>
        <button type="submit" class="btn">Create document</button>
    </form>
</section>

<section class="card">
    <h2 class="card-title">Documents</h2>

    <form method="get">
        <input type="search" name="q" placeholder="Search by title"
               value="<?= h($q) ?>" aria-label="Search documents by title">
        <button type="submit" class="btn">Search</button>
    </form>

    <?php if (empty($docs) && $q !== ''): ?>
        <p class="empty">No documents match "<?= h($q) ?>".</p>
    <?php elseif (empty($docs)): ?>
        <p class="empty">No documents yet.</p>
    <?php else: ?>
        <table class="data">
            <thead>
                <tr>
                    <th>Slug</th>
                    <th>Title</th>
                    <th>Creator</th>
                    <th>Created</th>
                    <th>Scheduled</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($docs as $d): ?>
                    <tr>
                        <td class="id"><?= h($d['slug']) ?></td>
                        <td><?= h($d['title']) ?></td>
                        <td><?= h($d['creator_name']) ?></td>
                        <td><?= h(utc_to_chicago_display($d['created_at'])) ?></td>
                        <td><?= $d['publish_at'] ? h(utc_to_chicago_display($d['publish_at'])) : '' ?></td>
                        <td><a href="/share.php?doc=<?= h($d['slug']) ?>" class="btn-link">Create share →</a></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
</section>

<?php render_footer(); ?>
