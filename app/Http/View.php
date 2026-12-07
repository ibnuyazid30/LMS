<?php
declare(strict_types=1);

namespace App\Http;

use App\Infra\Config;
use Psr\Http\Message\ResponseInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Render template Twig (auto-escape HTML aktif).
 */
final class View
{
    private Environment $twig;
    /** @var array<string,mixed> */
    private array $context = [];

    public function __construct(Config $config)
    {
        $loader = new FilesystemLoader($config->path('templates'));
        $debug = $config->bool('APP_DEBUG', false);
        $this->twig = new Environment($loader, [
            'cache' => $debug || $config->isTesting() ? false : $config->path('storage/cache/twig'),
            'auto_reload' => $debug,
            'strict_variables' => $debug,
            'autoescape' => 'html',
        ]);
        $tz = (string) $config->get('APP_TIMEZONE', 'Asia/Jakarta');
        $this->twig->getExtension(\Twig\Extension\CoreExtension::class)->setTimezone($tz);
        $this->twig->addGlobal('app_name', (string) $config->get('APP_NAME', 'LMS Sekolah'));
        $assetVersion = (string) $config->get('ASSET_VERSION', '');
        $this->twig->addGlobal('asset_version', $assetVersion !== '' ? $assetVersion : AssetVersion::compute($config->path('public/assets')));
        $this->twig->addFilter(new TwigFilter('tgl', [self::class, 'formatDate']));
        $this->twig->addFunction(new TwigFunction('role_label', [self::class, 'roleLabel']));
    }

    /** Konteks per request (user, csrf, flash) yang tersedia di semua template. */
    public function share(string $key, mixed $value): void
    {
        $this->context[$key] = $value;
    }

    public function shared(string $key): mixed
    {
        return $this->context[$key] ?? null;
    }

    public function fetch(string $template, array $data = []): string
    {
        return $this->twig->render($template, array_merge($this->context, $data));
    }

    public function render(ResponseInterface $response, string $template, array $data = [], int $status = 200): ResponseInterface
    {
        $response->getBody()->write($this->fetch($template, $data));
        return $response->withStatus($status)->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function twig(): Environment
    {
        return $this->twig;
    }

    public static function formatDate(mixed $value, string $format = 'd M Y H:i'): string
    {
        if ($value === null || $value === '') {
            return '-';
        }
        $dt = $value instanceof \DateTimeInterface ? $value : new \DateTimeImmutable((string) $value);
        $dt = (new \DateTimeImmutable('@' . $dt->getTimestamp()))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $out = $dt->format($format);
        return str_replace($dt->format('M'), $bulan[(int) $dt->format('n') - 1], $out);
    }

    public static function roleLabel(string $role): string
    {
        return match ($role) {
            'admin' => 'Admin',
            'teacher' => 'Guru',
            'student' => 'Siswa',
            default => $role,
        };
    }
}
