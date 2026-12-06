<?php
declare(strict_types=1);

namespace App\Infra;

/**
 * Konfigurasi dari environment variable, dengan file .env sebagai fallback.
 * Variabel environment asli selalu menang atas isi .env.
 */
final class Config
{
    /** @param array<string,string> $values */
    private function __construct(private array $values, public readonly string $basePath)
    {
    }

    public static function load(string $basePath): self
    {
        $values = [];
        $file = $basePath . '/.env';
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $v = trim($v);
                if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                    $v = substr($v, 1, -1);
                }
                $values[trim($k)] = $v;
            }
        }
        foreach (array_merge($_SERVER, $_ENV) as $k => $v) {
            if (is_string($k) && is_scalar($v) && preg_match('/^[A-Z][A-Z0-9_]*$/', $k)) {
                $values[$k] = (string) $v;
            }
        }
        $env = getenv();
        foreach ($env as $k => $v) {
            $values[$k] = $v;
        }
        return new self($values, $basePath);
    }

    /** @param array<string,string> $values */
    public static function fromArray(array $values, string $basePath = '.'): self
    {
        return new self($values, $basePath);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->values) && $this->values[$key] !== '' ? $this->values[$key] : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->get($key);
        return $v === null ? $default : (int) $v;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $v = $this->get($key);
        return $v === null ? $default : in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    public function isTesting(): bool
    {
        return $this->get('APP_ENV') === 'testing';
    }

    public function path(string $relative): string
    {
        return str_starts_with($relative, '/') ? $relative : $this->basePath . '/' . $relative;
    }
}
