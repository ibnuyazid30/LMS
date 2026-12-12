<?php
declare(strict_types=1);

namespace App\Infra\Storage;

use App\Infra\Config;
use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;

final class StorageFactory
{
    public static function create(Config $config): Storage
    {
        $driver = (string) $config->get('STORAGE_DRIVER', 'local');
        if ($driver === 's3') {
            $options = array_filter([
                'region' => (string) $config->get('S3_REGION', 'us-east-1'),
                'endpoint' => $config->get('S3_ENDPOINT'),
                'accessKeyId' => $config->get('S3_KEY'),
                'accessKeySecret' => $config->get('S3_SECRET'),
                'pathStyleEndpoint' => $config->bool('S3_PATH_STYLE', true) ? 'true' : 'false',
                'sendChunkedBody' => 'false',
            ], static fn ($v) => $v !== null && $v !== '');
            $adapter = new AsyncAwsS3Adapter(new S3Client($options), (string) $config->get('S3_BUCKET', 'lms'), (string) $config->get('S3_PREFIX', ''));
            return new Storage(new Filesystem($adapter), 's3');
        }
        $root = $config->path((string) $config->get('STORAGE_PATH', 'storage/app'));
        $adapter = new LocalFilesystemAdapter(
            $root,
            PortableVisibilityConverter::fromArray(['file' => ['public' => 0644, 'private' => 0644], 'dir' => ['public' => 0755, 'private' => 0755]]),
            LOCK_EX,
            LocalFilesystemAdapter::DISALLOW_LINKS,
        );
        return new Storage(new Filesystem($adapter), 'local', (string) $config->get('STORAGE_SERVE', 'xaccel'));
    }
}
