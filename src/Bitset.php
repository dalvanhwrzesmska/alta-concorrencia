<?php
declare(strict_types=1);

/**
 * Bitset compacto: 1 bit por ID.
 * 1.000.000 de IDs ocupam 125 KB, contra dezenas de MB de um array PHP de inteiros.
 */
final class Bitset
{
    private string $bytes;

    public function __construct(private readonly int $capacity)
    {
        if ($capacity <= 0) {
            throw new InvalidArgumentException('capacity must be positive');
        }
        $this->bytes = str_repeat("\0", intdiv($capacity + 7, 8));
    }

    public static function fromBytes(string $bytes, int $capacity): self
    {
        $b = new self($capacity);
        $b->bytes = str_pad(substr($bytes, 0, strlen($b->bytes)), strlen($b->bytes), "\0");
        return $b;
    }

    public function set(int $id): void
    {
        $this->assertRange($id);
        $byte = intdiv($id, 8);
        $this->bytes[$byte] = chr(ord($this->bytes[$byte]) | (1 << ($id % 8)));
    }

    public function has(int $id): bool
    {
        $this->assertRange($id);
        return (ord($this->bytes[intdiv($id, 8)]) & (1 << ($id % 8))) !== 0;
    }

    /** Marca e devolve true se estava livre (operação atômica dentro do processo/lock). */
    public function claim(int $id): bool
    {
        if ($this->has($id)) {
            return false;
        }
        $this->set($id);
        return true;
    }

    public function countUsed(): int
    {
        $n = 0;
        foreach (str_split($this->bytes) as $ch) {
            $n += substr_count(decbin(ord($ch)), '1');
        }
        return $n;
    }

    public function toBytes(): string { return $this->bytes; }
    public function capacity(): int { return $this->capacity; }

    private function assertRange(int $id): void
    {
        if ($id < 0 || $id >= $this->capacity) {
            throw new OutOfRangeException("id $id fora de 0.." . ($this->capacity - 1));
        }
    }
}
