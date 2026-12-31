<?php

declare(strict_types=1);

use Pollora\Adi\Infrastructure\Discovery\MissionDiscovery;
use Pollora\Adi\MissionRegistry;
use Pollora\Discovery\Domain\Models\DiscoveryLocation;
use Pollora\Discovery\Infrastructure\Services\DiscoveryCacheManager;
use Pollora\Discovery\Infrastructure\Services\DiscoveryEngine;
use Spatie\StructureDiscoverer\Cache\FileDiscoverCacheDriver;

it('declares the classes marked as missions, and loads none before it is asked for', function (): void {
    // The real path: on macOS the temporary directory is a symlink, and the cache is keyed by path.
    $root = realpath(sys_get_temp_dir()).'/adi-'.bin2hex(random_bytes(6));
    $namespace = 'AdiScan'.bin2hex(random_bytes(4));
    mkdir($root.'/missions', recursive: true);
    mkdir($root.'/cache');
    $header = "<?php\n\nnamespace {$namespace};\n\nuse Pollora\\Adi\\Attributes\\Mission as Marked;\nuse Pollora\\Adi\\Attributes\\Step;\n\n";
    $body = " { #[Step('writer')] public function write(): array { return []; } }\n";
    file_put_contents($root.'/missions/News.php', $header."#[Marked('news')]\nfinal class News".$body);
    file_put_contents($root.'/missions/Base.php', $header."#[Marked('base')]\nabstract class Base".$body);
    file_put_contents($root.'/missions/Unmarked.php', $header.'final class Unmarked'.$body);

    try {
        (new ReflectionProperty(DiscoveryCacheManager::class, 'structuresCache'))->setValue(null, []);
        $missions = new MissionRegistry;

        (new DiscoveryEngine(cacheManager: new DiscoveryCacheManager(new FileDiscoverCacheDriver($root.'/cache'))))
            ->addLocation(new DiscoveryLocation('AdiScan\\', $root.'/missions'))
            ->addDiscovery('missions', new MissionDiscovery($missions))
            ->run();

        expect(class_exists($namespace.'\\News', false))->toBeFalse();

        require $root.'/missions/News.php';

        expect(array_keys($missions->all()))->toBe(['news']);
    } finally {
        foreach ([...glob($root.'/*/*') ?: [], ...glob($root.'/*') ?: [], $root] as $path) {
            is_dir($path) ? rmdir($path) : unlink($path);
        }
    }
});
