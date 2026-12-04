<?php

declare(strict_types=1);

// Creates the benchmark's throwaway SQLite file (argv[1]) with 1000 items.
// Never point this at a real database: it drops and recreates `items`.

$file = $argv[1] ?? '';
if ($file === '' || !str_ends_with($file, '/database/bench.sqlite')) {
    fwrite(STDERR, "seed.php: expected <app>/database/bench.sqlite\n");
    exit(2);
}
@unlink($file);
$pdo = new PDO('sqlite:' . $file);
$pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT NOT NULL, price REAL NOT NULL, stock INTEGER NOT NULL)');
$pdo->beginTransaction();
$insert = $pdo->prepare('INSERT INTO items (id, name, price, stock) VALUES (?, ?, ?, ?)');
mt_srand(7);
for ($i = 1; $i <= 1000; $i++) {
    $insert->execute([$i, 'Item ' . $i, mt_rand(100, 99999) / 100, mt_rand(0, 500)]);
}
$pdo->commit();
echo "seeded 1000 items\n";
