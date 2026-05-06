<?php

function slugify(string $title): string {
    $s = strtolower($title);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}

function unique_slug(PDO $pdo, string $title): string {
    $base = slugify($title);
    if ($base === '') {
        $base = random_token(3);
    }

    $check = $pdo->prepare('SELECT 1 FROM documents WHERE slug = ?');

    for ($i = 1; $i <= 100; $i++) {
        $candidate = $i === 1 ? $base : "{$base}-{$i}";
        $check->execute([$candidate]);
        if ($check->fetchColumn() === false) {
            return $candidate;
        }
    }

    return "{$base}-" . random_token(3);
}
