<?php
declare(strict_types=1);

namespace App\Http\Session;

use App\Infra\Config;

/**
 * Session PHP native. Di produksi handler-nya Redis (session.save_handler=redis
 * diatur di php.ini / .env), sehingga aplikasi stateless dan bisa diskalakan.
 */
final class NativeSession implements SessionStore
{
    private bool $started = false;

    public function __construct(private Config $config)
    {
    }

    public function start(): void
    {
        if ($this->started || session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;
            return;
        }
        $handler = (string) $this->config->get('SESSION_HANDLER', 'redis');
        if ($handler === 'redis' && extension_loaded('redis')) {
            $auth = (string) $this->config->get('REDIS_PASSWORD', '');
            $path = sprintf(
                'tcp://%s:%d?database=%d&prefix=sess:%s',
                $this->config->get('REDIS_HOST', '127.0.0.1'),
                $this->config->int('REDIS_PORT', 6379),
                $this->config->int('REDIS_SESSION_DB', $this->config->int('REDIS_DB', 0)),
                $auth !== '' ? '&auth=' . rawurlencode($auth) : ''
            );
            ini_set('session.save_handler', 'redis');
            ini_set('session.save_path', $path);
            // Lock dihidupkan agar penulisan session tidak saling timpa; endpoint ringan
            // memanggil close() secepatnya supaya lock dilepas.
            ini_set('redis.session.locking_enabled', '1');
            ini_set('redis.session.lock_expire', '10');
            ini_set('redis.session.lock_wait_time', '20000');
            ini_set('redis.session.lock_retries', '250');
        }
        $lifetime = $this->config->int('SESSION_LIFETIME', 28800);
        ini_set('session.gc_maxlifetime', (string) $lifetime);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '6');
        session_name((string) $this->config->get('SESSION_NAME', 'lms_sid'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $this->config->bool('SESSION_SECURE_COOKIE', false),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        $this->started = true;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->start();
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->start();
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        $this->start();
        unset($_SESSION[$key]);
    }

    public function regenerate(): void
    {
        $this->start();
        session_regenerate_id(true);
    }

    public function destroy(): void
    {
        $this->start();
        $_SESSION = [];
        session_destroy();
        $this->started = false;
    }

    public function close(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public function flash(string $type, string $message): void
    {
        $this->start();
        $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
    }

    public function takeFlashes(): array
    {
        $this->start();
        $f = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return $f;
    }
}
