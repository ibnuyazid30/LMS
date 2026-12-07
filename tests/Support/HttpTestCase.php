<?php
declare(strict_types=1);

namespace Tests\Support;

use App\Http\Session\ArraySession;
use App\Http\Session\SessionStore;
use App\Infra\Config;
use App\Infra\Db;
use App\Infra\Storage\Storage;
use App\Infra\Storage\StorageFactory;
use App\Kernel;
use Slim\Psr7\UploadedFile;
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
    protected Storage $storage;
    protected string $storageRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $config = Config::load(dirname(__DIR__, 2));
        $this->session = new ArraySession();
        $this->redis = new \Redis();
        $this->redis->connect((string) $config->get('REDIS_HOST', '127.0.0.1'), $config->int('REDIS_PORT', 6379));
        $this->redis->select($config->int('REDIS_DB_TEST', 15));
        $this->redis->flushDB();
        $this->storageRoot = sys_get_temp_dir() . '/lms-test-storage-' . bin2hex(random_bytes(4));
        $this->storage = StorageFactory::create(Config::fromArray([
            'STORAGE_DRIVER' => 'local', 'STORAGE_PATH' => $this->storageRoot, 'STORAGE_SERVE' => 'xaccel',
        ]));
        $this->app = Kernel::create($config, [
            Db::class => $this->db,
            SessionStore::class => $this->session,
            \Redis::class => $this->redis,
            Storage::class => $this->storage,
        ]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->storageRoot));
        parent::tearDown();
    }

    /** File unggahan untuk request multipart (file sumber disalin agar aman dipindah). */
    protected function uploaded(string $path, string $clientName, int $error = UPLOAD_ERR_OK): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'upl');
        copy($path, $copy);
        return new UploadedFile($copy, $clientName, null, filesize($copy) ?: 0, $error);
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

    /** POST berbadan JSON (seperti fetch dari attempt.js). */
    protected function postJson(string $uri, array $data, array $headers = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', $uri, ['REMOTE_ADDR' => $headers['X-Test-Ip'] ?? '10.0.0.1'])
            ->withBody((new StreamFactory())->createStream(json_encode($data, JSON_THROW_ON_ERROR)))
            ->withHeader('Content-Type', 'application/json');
        foreach ($headers as $k => $v) {
            $request = $request->withHeader($k, $v);
        }
        return $this->app->handle($request);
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
