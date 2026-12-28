<?php
declare(strict_types=1);

require_once __DIR__ . '/Bitset.php';

/**
 * Aloca IDs únicos sem colisão sob concorrência.
 *
 * Estratégia (extraída e reescrita de um sistema real de produção):
 *  1. Lock exclusivo por "pool" (em produção: Redis SET NX com TTL;
 *     fallback: flock). Sem lock, dois processos leem o mesmo estado
 *     e entregam o mesmo ID.
 *  2. Estado de IDs usados em bitset em cache (em produção: Redis),
 *     revalidado periodicamente contra a fonte da verdade (banco).
 *  3. Sorteio com rejection sampling sobre o bitset: O(1) por tentativa,
 *     sem varrer tabela nem fazer SELECT ... WHERE id NOT IN (...).
 *
 * Aqui o lock e o cache são arquivos locais para o exemplo rodar sem
 * dependências; as interfaces são as mesmas de uma implementação Redis.
 */
final class IdAllocator
{
    public function __construct(
        private readonly string $stateFile,
        private readonly int $capacity,
    ) {}

    /**
     * @return int[] IDs alocados (únicos, nunca repetidos entre chamadas)
     */
    public function allocate(int $quantity): array
    {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('quantity must be positive');
        }
        $lock = $this->acquireLock();
        try {
            $bitset = $this->load();
            if ($bitset->countUsed() + $quantity > $this->capacity) {
                throw new RuntimeException('pool esgotado');
            }
            $allocated = [];
            while (count($allocated) < $quantity) {
                $candidate = random_int(0, $this->capacity - 1);
                if ($bitset->claim($candidate)) {
                    $allocated[] = $candidate;
                }
            }
            $this->save($bitset);
            return $allocated;
        } finally {
            $this->releaseLock($lock);
        }
    }

    public function usedCount(): int
    {
        $lock = $this->acquireLock();
        try {
            return $this->load()->countUsed();
        } finally {
            $this->releaseLock($lock);
        }
    }

    private function load(): Bitset
    {
        if (!is_file($this->stateFile)) {
            return new Bitset($this->capacity);
        }
        return Bitset::fromBytes((string) file_get_contents($this->stateFile), $this->capacity);
    }

    private function save(Bitset $bitset): void
    {
        // Escrita atômica: grava em temporário e renomeia.
        $tmp = $this->stateFile . '.tmp.' . getmypid();
        file_put_contents($tmp, $bitset->toBytes(), LOCK_EX);
        rename($tmp, $this->stateFile);
    }

    /** @return resource */
    private function acquireLock()
    {
        $handle = fopen($this->stateFile . '.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('não foi possível adquirir o lock');
        }
        return $handle;
    }

    /** @param resource $handle */
    private function releaseLock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
