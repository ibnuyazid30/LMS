<?php
declare(strict_types=1);

namespace Tests\Support;

use App\Http\Session\ArraySession;
use App\Http\Session\SessionStore;
use App\Infra\Config;
use App\Infra\Db;
use App\Kernel;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Basis tes HTTP: menjalankan aplikasi Slim sungguhan di dalam proses,
 * dengan session berbasis array dan database tes (transaksi di-rollback).
 */
abstract class HttpTestCase extends DbTestCase
{
    protected App $app;
    protected ArraySession $session;
    protected \Redis $redis;

    protected function setUp(): void
    {
        parent::setUp();
        $config = Config::load(dirname(__DIR__, 2));
        $this->session = new ArraySession();
        $this->redis = new \Redis();
        $this->redis->connect((string) $config->get('REDIS_HOST', '127.0.0.1'), $config->int('REDIS_PORT', 6379));
        $this->redis->select($config->int('REDIS_DB_TEST', 15));
        $this->redis->flushDB();
        $this->app = Kernel::create($config, [
            Db::class => $this->db,
            SessionStore::class => $this->session,
            \Redis::class => $this->redis,
        ]);
    }

    /**
     * @param array<string,mixed> $form
     * @param array<string,string> $headers
     */
    protected function request(string $method, string $uri, array $form = [], array $headers = [], array $files = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $uri, ['REMOTE_ADDR' => $headers['X-Test-Ip'] ?? '10.0.0.1']);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $request = $request->withQueryParams($query);
        foreach ($headers as $k => $v) {
            $request = $request->withHeader($k, $v);
        }
        if ($method !== 'GET') {
            if (!array_key_exists('_csrf', $form) && !isset($headers['X-CSRF-Token'])) {
                $form['_csrf'] = $this->csrfToken();
            }
            $request = $request->withParsedBody($form)
                ->withBody((new StreamFactory())->createStream(http_build_query($form)))
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        }
        if ($files) {
            $request = $request->withUploadedFiles($files);
        }
        return $this->app->handle($request);
    }

    protected function get(string $uri, array $headers = []): ResponseInterface
    {
        return $this->request('GET', $uri, [], $headers);
    }

    protected function post(string $uri, array $form = [], array $headers = []): ResponseInterface
    {
        return $this->request('POST', $uri, $form, $headers);
    }

    protected function csrfToken(): string
    {
        $token = $this->session->get('_csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(16));
            $this->session->set('_csrf', $token);
        }
        return $token;
    }

    /** @param array<string,mixed> $overrides */
    protected function createUser(string $role = 'student', array $overrides = []): array
    {
        static $n = 0;
        $n++;
        $row = array_merge([
            'username' => $role . '_' . $n . '_' . bin2hex(random_bytes(3)),
            'name' => ucfirst($role) . " $n",
            'email' => null,
            'password_hash' => password_hash('rahasia123', PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1]),
            'role' => $role,
        ], $overrides);
        $row['id'] = $this->db->insert('users', $row);
        return $this->db->one('SELECT * FROM users WHERE id = ?', [$row['id']]);
    }

    protected function actingAs(array $user): static
    {
        $this->session->set('uid', (int) $user['id']);
        return $this;
    }

    protected function body(ResponseInterface $r): string
    {
        return (string) $r->getBody();
    }
}
