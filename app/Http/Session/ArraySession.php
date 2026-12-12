<?php
declare(strict_types=1);

namespace App\Http\Session;

/** Session di memori, untuk tes. */
final class ArraySession implements SessionStore
{
    /** @var array<string,mixed> */
    private array $data = [];
    public int $regenerated = 0;
    public bool $closed = false;

    public function start(): void
    {
        $this->closed = false;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
    }

    public function regenerate(): void
    {
        $this->regenerated++;
    }

    public function destroy(): void
    {
        $this->data = [];
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function flash(string $type, string $message): void
    {
        $this->data['_flash'][] = ['type' => $type, 'message' => $message];
    }

    public function takeFlashes(): array
    {
        $f = $this->data['_flash'] ?? [];
        unset($this->data['_flash']);
        return $f;
    }
}
