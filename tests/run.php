<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/IdAllocator.php';

$fail = 0;
function check(string $name, bool $ok): void {
    global $fail;
    echo ($ok ? "ok   " : "FAIL ") . $name . PHP_EOL;
    if (!$ok) $fail++;
}

// Bitset básico
$b = new Bitset(1000);
check('bitset vazio', $b->countUsed() === 0 && !$b->has(42));
check('claim livre', $b->claim(42) === true && $b->has(42));
check('claim repetido recusado', $b->claim(42) === false);
check('serialização preserva estado', Bitset::fromBytes($b->toBytes(), 1000)->has(42));
check('1M de IDs = 125 KB', strlen((new Bitset(1_000_000))->toBytes()) === 125_000);

// Alocador: sem colisão entre chamadas
$state = sys_get_temp_dir() . '/idalloc_' . uniqid() . '.bin';
$a = new IdAllocator($state, 10_000);
$all = [];
for ($i = 0; $i < 20; $i++) {
    $all = array_merge($all, $a->allocate(100));
}
check('2000 IDs únicos entre 20 chamadas', count($all) === 2000 && count(array_unique($all)) === 2000);
check('usedCount consistente', $a->usedCount() === 2000);

// Pool esgotado
$small = new IdAllocator($state . '.small', 10);
$small->allocate(10);
try { $small->allocate(1); check('pool esgotado lança exceção', false); }
catch (RuntimeException) { check('pool esgotado lança exceção', true); }

@unlink($state); @unlink($state . '.lock'); @unlink($state . '.small'); @unlink($state . '.small.lock');
exit($fail === 0 ? 0 : 1);
