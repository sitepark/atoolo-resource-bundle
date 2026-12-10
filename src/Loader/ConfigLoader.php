<?php

declare(strict_types=1);

namespace Atoolo\Resource\Loader;

use Atoolo\Resource\ResourceChannel;
use Atoolo\Resource\ResourceLanguage;
use Atoolo\Resource\Service\LangPathService;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Loads configurations the CMS publishes as PHP files (`return [...]`) below
 * the config directory of the resource channel.
 *
 * For a language other than the default the translation
 * `<path>.translations/<locale>.php` is preferred, as for resources; without
 * a translation the source file is used. The files are read on each request
 * (not aggregated into the resources), so a changed config needs no
 * regeneration of the pages. Results are cached per path and language until
 * the service is reset.
 */
#[AsAlias(id: 'atoolo_resource.config_loader')]
#[AutoconfigureTag('kernel.reset', ['method' => 'reset'])]
class ConfigLoader implements ResetInterface
{
    /** @var array<string, ?array<array-key, mixed>> */
    private array $cache = [];

    public function __construct(
        #[Autowire(service: 'atoolo_resource.resource_channel')]
        private readonly ResourceChannel $resourceChannel,
        #[Autowire(service: 'atoolo_resource.lang_path_service')]
        private readonly LangPathService $langPathService,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * @param string $path path of the config relative to the config
     *   directory, e.g. `/ai-content-labeling/image/x.php`
     * @return ?array<array-key, mixed> null if the config does not exist,
     *   lies outside the config directory, cannot be loaded or does not
     *   return an array
     */
    public function load(string $path, ResourceLanguage $lang): ?array
    {
        $locale = $this->langPathService->langToLocale($lang);
        $cacheKey = $path . '|' . $locale;
        if (!array_key_exists($cacheKey, $this->cache)) {
            $this->cache[$cacheKey] = $this->loadUncached($path, $locale);
        }
        return $this->cache[$cacheKey];
    }

    public function reset(): void
    {
        $this->cache = [];
    }

    /**
     * @return ?array<array-key, mixed>
     */
    private function loadUncached(string $path, string $locale): ?array
    {
        $file = $this->locate($path, $locale);
        if ($file === null) {
            return null;
        }

        $saveErrorReporting = error_reporting();
        try {
            error_reporting(E_ERROR | E_PARSE);
            ob_start();
            $data = (static fn(string $file): mixed => require $file)($file);
        } catch (Throwable $e) {
            $this->logger->warning(
                'config cannot be loaded',
                ['file' => $file, 'exception' => $e],
            );
            return null;
        } finally {
            ob_end_clean();
            error_reporting($saveErrorReporting);
        }

        if (!is_array($data)) {
            $this->logger->warning(
                'config does not return an array',
                ['file' => $file],
            );
            return null;
        }
        return $data;
    }

    private function locate(string $path, string $locale): ?string
    {
        $configDir = $this->resourceChannel->configDir;
        if ($path === '' || str_contains($path, "\0")) {
            $this->logger->warning('invalid config path', ['path' => $path]);
            return null;
        }
        $baseDir = $configDir === '' ? false : realpath($configDir);
        if ($baseDir === false) {
            $this->logger->warning(
                'config dir not found',
                ['path' => $path, 'configDir' => $configDir],
            );
            return null;
        }

        $file = $baseDir . '/' . ltrim($path, '/');
        $candidates = $locale !== ''
            ? [$file . '.translations/' . $locale . '.php', $file]
            : [$file];
        foreach ($candidates as $candidate) {
            $realFile = realpath($candidate);
            if ($realFile === false || !is_file($realFile)) {
                continue;
            }
            if (!str_starts_with($realFile, $baseDir . '/')) {
                $this->logger->warning(
                    'config outside of the config dir',
                    ['path' => $path, 'configDir' => $configDir],
                );
                return null;
            }
            return $realFile;
        }

        // e.g. a config that is not published (yet)
        $this->logger->debug(
            'config not found',
            ['path' => $path, 'configDir' => $configDir],
        );
        return null;
    }
}
