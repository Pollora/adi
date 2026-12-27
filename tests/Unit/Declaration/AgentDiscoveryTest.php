<?php

declare(strict_types=1);

use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Infrastructure\Discovery\AgentDiscovery;
use Pollora\Discovery\Domain\Models\DiscoveryLocation;
use Pollora\Discovery\Infrastructure\Services\DiscoveryCacheManager;
use Pollora\Discovery\Infrastructure\Services\DiscoveryEngine;
use Spatie\StructureDiscoverer\Cache\FileDiscoverCacheDriver;

/**
 * Run discovery as a new request would: only the cache on disk is left from the last one.
 */
function discoverAgents(string $directory, string $cache): AgentRegistry
{
    (new ReflectionProperty(DiscoveryCacheManager::class, 'structuresCache'))->setValue(null, []);

    $agents = new AgentRegistry;

    (new DiscoveryEngine(cacheManager: new DiscoveryCacheManager(new FileDiscoverCacheDriver($cache))))
        ->addLocation(new DiscoveryLocation('AdiScan\\', $directory))
        ->addDiscovery('agents', new AgentDiscovery($agents))
        ->run();

    return $agents;
}

beforeEach(function (): void {
    // The real path: on macOS the temporary directory is a symlink, and the cache is keyed by path.
    $this->root = realpath(sys_get_temp_dir()).'/adi-'.bin2hex(random_bytes(6));
    $this->namespace = 'AdiScan'.bin2hex(random_bytes(4));
    mkdir($this->root.'/agents', recursive: true);
    mkdir($this->root.'/cache');

    $header = "<?php\n\nnamespace {$this->namespace};\n\nuse Pollora\\Adi\\Attributes\\Agent as Marked;\nuse Pollora\\Adi\\BaseAgent;\n\n";
    $body = " extends BaseAgent\n{\n    public function instructions(): string\n    {\n        return 'Work.';\n    }\n}\n";

    file_put_contents($this->root.'/agents/Worker.php', $header."#[Marked('worker')]\nfinal class Worker".$body);
    file_put_contents($this->root.'/agents/Base.php', $header."#[Marked('base')]\nabstract class Base".$body);
    file_put_contents($this->root.'/agents/Unmarked.php', $header.'final class Unmarked'.$body);
    file_put_contents($this->root.'/agents/Helper.php', $header.'interface Helper {}');
});

afterEach(function (): void {
    foreach ([...glob($this->root.'/*/*') ?: [], ...glob($this->root.'/*') ?: [], $this->root] as $path) {
        is_dir($path) ? rmdir($path) : unlink($path);
    }
});

it('declares the classes that carry the attribute, and only those', function (): void {
    $agents = discoverAgents($this->root.'/agents', $this->root.'/cache');

    require $this->root.'/agents/Worker.php';

    expect($agents->ids())->toBe(['worker']);
});

it('loads no class, so a fatal error in an agent does not take the site down', function (): void {
    discoverAgents($this->root.'/agents', $this->root.'/cache');

    expect(class_exists($this->namespace.'\\Worker', false))->toBeFalse();
});

it('reads no file once the cache is warm (PERF-02)', function (): void {
    discoverAgents($this->root.'/agents', $this->root.'/cache');

    // Nothing is left to read: whatever is found now comes from the cache.
    $worker = (string) file_get_contents($this->root.'/agents/Worker.php');
    array_map(unlink(...), glob($this->root.'/agents/*') ?: []);
    rmdir($this->root.'/agents');

    $agents = discoverAgents($this->root.'/agents', $this->root.'/cache');

    file_put_contents($this->root.'/worker.php', $worker);
    require $this->root.'/worker.php';

    expect($agents->ids())->toBe(['worker']);
});
