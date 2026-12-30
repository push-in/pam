<?php

declare(strict_types=1);

// Creates the TechEmpower tables in the benchmark database: `world` (10,000
// rows, a random number from 1 to 10,000 each) and `fortune` (the 12 messages of
// the test). Every server reads the same rows. php seed.php <dsn> <user>

$pdo = new PDO($argv[1], $argv[2], null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP TABLE IF EXISTS world, fortune');
$pdo->exec('CREATE TABLE world (id integer PRIMARY KEY, randomnumber integer NOT NULL)');
$pdo->exec('CREATE TABLE fortune (id integer PRIMARY KEY, message varchar(2048) NOT NULL)');

mt_srand(1553);
$pdo->beginTransaction();
$insert = $pdo->prepare('INSERT INTO world (id, randomnumber) VALUES (?, ?)');
for ($id = 1; $id <= 10_000; $id++) {
    $insert->execute([$id, mt_rand(1, 10_000)]);
}
$fortunes = [
    'fortune: No such file or directory',
    "A computer scientist is someone who fixes things that aren't broken.",
    'After enough decimal places, nobody gives a damn.',
    'A bad random number generator: 1, 1, 1, 1, 1, 4.33e+67, 1, 1, 1',
    'A computer program does what you tell it to do, not what you want it to do.',
    'Emacs is a nice operating system, but I prefer UNIX. — Tom Christaensen',
    'Any program that runs right is obsolete.',
    'A list is only as strong as its weakest link. — Donald Knuth',
    'Feature: A bug with seniority.',
    'Computers make very fast, very accurate mistakes.',
    '<script>alert("This should not be displayed in a browser alert box.");</script>',
    'フレームワークのベンチマーク',
];
$insert = $pdo->prepare('INSERT INTO fortune (id, message) VALUES (?, ?)');
foreach ($fortunes as $index => $message) {
    $insert->execute([$index + 1, $message]);
}
$pdo->commit();
$pdo->exec('ANALYZE world');
$pdo->exec('ANALYZE fortune');
echo "seeded 10000 worlds and 12 fortunes\n";
