<?php

declare(strict_types=1);

namespace Fluxx\Tests\Ui;

use Fluxx\Ui\AssetVersion;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AssetVersionTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/fluxx-asset-version-'.uniqid('', true);
        mkdir($this->directory.'/src/Resources/public/scripts', recursive: true);
        mkdir($this->directory.'/src/Resources/public/styles', recursive: true);
        file_put_contents($this->directory.'/src/Resources/public/scripts/app.js', 'js');
        file_put_contents($this->directory.'/src/Resources/public/styles/app.css', 'css');
        file_put_contents($this->directory.'/logo.png', 'logo');
    }

    protected function tearDown(): void
    {
        unlink($this->directory.'/src/Resources/public/scripts/app.js');
        unlink($this->directory.'/src/Resources/public/styles/app.css');
        unlink($this->directory.'/logo.png');
        rmdir($this->directory.'/src/Resources/public/scripts');
        rmdir($this->directory.'/src/Resources/public/styles');
        rmdir($this->directory.'/src/Resources/public');
        rmdir($this->directory.'/src/Resources');
        rmdir($this->directory.'/src');
        rmdir($this->directory);
    }

    #[Test]
    public function itStaysTheSameWhileTheAssetsDoNotChange(): void
    {
        self::assertSame(
            (new AssetVersion($this->directory))->current(),
            (new AssetVersion($this->directory))->current(),
        );
    }

    #[Test]
    public function itChangesWithTheContentOfAnyAsset(): void
    {
        $initial = (new AssetVersion($this->directory))->current();

        foreach (['src/Resources/public/scripts/app.js', 'src/Resources/public/styles/app.css', 'logo.png'] as $asset) {
            file_put_contents($this->directory.'/'.$asset, 'changed '.$asset);

            self::assertNotSame($initial, (new AssetVersion($this->directory))->current(), $asset);
        }
    }

    #[Test]
    public function itCoversTheAssetsShippedByThePackage(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', (new AssetVersion())->current());
        self::assertNotSame((new AssetVersion($this->directory))->current(), (new AssetVersion())->current());
    }
}
