<?php

declare(strict_types=1);

// CPU work for `pam cpu.php N`: fib, sort, map and object work.

final class Point
{
    public function __construct(public float $x, public float $y)
    {
    }

    public function add(Point $o): Point
    {
        return new Point($this->x + $o->x, $this->y + $o->y);
    }
}

function fib(int $n): int
{
    return $n < 2 ? $n : fib($n - 1) + fib($n - 2);
}

$n = (int) ($argv[1] ?? 20);
$sum = fib($n + 5);

mt_srand(42);
$data = [];
for ($i = 0; $i < 20000 * max(1, intdiv($n, 10)); $i++) {
    $data[] = mt_rand();
}
sort($data);
$sum += $data[intdiv(count($data), 2)] % 1000;

$words = array_map(static fn (int $v): string => dechex($v), array_slice($data, 0, 50000));
$map = [];
foreach ($words as $w) {
    $map[substr($w, 0, 3)] = ($map[substr($w, 0, 3)] ?? 0) + strlen($w);
}
ksort($map);
$sum += count($map);

$p = new Point(0.0, 0.0);
for ($i = 0; $i < 100000 * max(1, intdiv($n, 10)); $i++) {
    $p = $p->add(new Point(1.0, 0.5));
}
$sum += (int) $p->y;

echo $sum, "\n";
