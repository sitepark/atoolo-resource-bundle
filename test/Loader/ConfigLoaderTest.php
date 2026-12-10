<?php

declare(strict_types=1);

namespace Atoolo\Resource\Test\Loader;

use Atoolo\Resource\Loader\ConfigLoader;
use Atoolo\Resource\ResourceChannel;
use Atoolo\Resource\ResourceLanguage;
use Atoolo\Resource\Service\LangPathService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(ConfigLoader::class)]
class ConfigLoaderTest extends TestCase
{
    private const BASE_DIR = __DIR__ . '/../resources/Loader/ConfigLoader';

    private const CONFIG = '/notice/generated.php';

    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testLoad(): void
    {
        $this->logger->expects($this->never())->method('warning');

        $this->assertEquals(
            ['key' => 'generated', 'title' => 'Generiert'],
            $this->createLoader()->load(self::CONFIG, ResourceLanguage::default()),
        );
    }

    public function testLoadWithoutLeadingSlash(): void
    {
        $config = $this->createLoader()->load(
            ltrim(self::CONFIG, '/'),
            ResourceLanguage::default(),
        );

        $this->assertEquals('Generiert', $config['title'] ?? null);
    }

    public function testLoadTranslation(): void
    {
        $config = $this->createLoader()->load(self::CONFIG, ResourceLanguage::of('en'));

        $this->assertEquals('Generated', $config['title'] ?? null);
    }

    public function testLoadSourceIfTranslationIsMissing(): void
    {
        $config = $this->createLoader(['en_US', 'fr_FR'])
            ->load(self::CONFIG, ResourceLanguage::of('fr'));

        $this->assertEquals('Generiert', $config['title'] ?? null);
    }

    public function testLoadSourceForUnknownLanguage(): void
    {
        $config = $this->createLoader()->load(self::CONFIG, ResourceLanguage::of('it'));

        $this->assertEquals('Generiert', $config['title'] ?? null);
    }

    public function testDiscardsOutput(): void
    {
        $level = ob_get_level();

        $config = $this->createLoader()->load('/output.php', ResourceLanguage::default());

        $this->assertEquals(
            [['title' => 'with output'], $level],
            [$config, ob_get_level()],
        );
        $this->expectOutputString('');
    }

    public function testRestoresErrorReporting(): void
    {
        $level = error_reporting();

        $this->createLoader()->load(self::CONFIG, ResourceLanguage::default());
        $this->createLoader()->load('/throws.php', ResourceLanguage::default());

        $this->assertEquals($level, error_reporting());
    }

    public function testCachePerLanguage(): void
    {
        $loader = $this->createLoader();

        $source = $loader->load(self::CONFIG, ResourceLanguage::default());
        $translated = $loader->load(self::CONFIG, ResourceLanguage::of('en'));

        $this->assertEquals(
            ['Generiert', 'Generated'],
            [$source['title'] ?? null, $translated['title'] ?? null],
        );
    }

    public function testCacheUntilReset(): void
    {
        $configDir = sys_get_temp_dir() . '/' . uniqid('config-loader-', true);
        mkdir($configDir);
        try {
            $loader = $this->createLoader([], $configDir);
            $this->assertNull($loader->load('/late.php', ResourceLanguage::default()));

            file_put_contents($configDir . '/late.php', '<?php return ["title" => "late"];');
            $this->assertNull(
                $loader->load('/late.php', ResourceLanguage::default()),
                'cached result expected',
            );

            $loader->reset();
            $this->assertEquals(
                ['title' => 'late'],
                $loader->load('/late.php', ResourceLanguage::default()),
            );
        } finally {
            @unlink($configDir . '/late.php');
            @rmdir($configDir);
        }
    }

    public function testMissingConfigIsLoggedAsDebug(): void
    {
        $this->logger->expects($this->never())->method('warning');
        $this->logger->expects($this->once())
            ->method('debug')
            ->with('config not found');

        $this->assertNull(
            $this->createLoader()->load('/missing.php', ResourceLanguage::default()),
        );
    }

    public function testConfigOutsideOfConfigDir(): void
    {
        $this->assertNull(
            $this->createLoader()->load('/../outside.php', ResourceLanguage::default()),
        );
    }

    public function testSymlinkOutsideOfConfigDir(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with('config outside of the config dir');

        $this->assertNull(
            $this->createLoader()->load('/link-outside.php', ResourceLanguage::default()),
        );
    }

    public function testSiblingWithConfigDirAsPrefix(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with('config outside of the config dir');

        $this->assertNull(
            $this->createLoader()->load(
                '/../configs-sibling/secret.php',
                ResourceLanguage::default(),
            ),
        );
    }

    public function testDirectory(): void
    {
        $this->assertNull(
            $this->createLoader()->load('/notice', ResourceLanguage::default()),
        );
    }

    public function testEmptyPath(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with('invalid config path');

        $this->assertNull(
            $this->createLoader()->load('', ResourceLanguage::default()),
        );
    }

    public function testNulByte(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with('invalid config path');

        $this->assertNull(
            $this->createLoader()->load(self::CONFIG . "\0", ResourceLanguage::default()),
        );
    }

    public function testNoConfigDir(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with('config dir not found');

        $this->assertNull(
            $this->createLoader([], '')->load(self::CONFIG, ResourceLanguage::default()),
        );
    }

    public function testMissingConfigDir(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with('config dir not found');

        $this->assertNull(
            $this->createLoader([], self::BASE_DIR . '/missing')
                ->load(self::CONFIG, ResourceLanguage::default()),
        );
    }

    public function testConfigReturnsNoArray(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with('config does not return an array');

        $this->assertNull(
            $this->createLoader()->load('/no-array.php', ResourceLanguage::default()),
        );
    }

    public function testConfigThrows(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with('config cannot be loaded');

        $this->assertNull(
            $this->createLoader()->load('/throws.php', ResourceLanguage::default()),
        );
    }

    public function testWithoutLogger(): void
    {
        $resourceChannel = $this->createResourceChannel(['en_US'], self::BASE_DIR . '/configs');
        $loader = new ConfigLoader($resourceChannel, new LangPathService($resourceChannel));

        $this->assertNull($loader->load('/throws.php', ResourceLanguage::default()));
    }

    /**
     * @param string[] $translationLocales
     */
    private function createLoader(
        array $translationLocales = ['en_US'],
        ?string $configDir = null,
    ): ConfigLoader {
        $resourceChannel = $this->createResourceChannel(
            $translationLocales,
            $configDir ?? self::BASE_DIR . '/configs',
        );
        return new ConfigLoader(
            $resourceChannel,
            new LangPathService($resourceChannel),
            $this->logger,
        );
    }

    /**
     * @param string[] $translationLocales
     */
    private function createResourceChannel(
        array $translationLocales,
        string $configDir,
    ): ResourceChannel {
        return ResourceChannel::create([
            'locale' => 'de_DE',
            'baseDir' => self::BASE_DIR,
            'configDir' => $configDir,
            'translationLocales' => $translationLocales,
        ]);
    }
}
