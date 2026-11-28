<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class SuiteTranslationsTest extends TestCase
{
    #[Test]
    public function everyLanguageFluxxShipsTranslatesTheSuiteTexts(): void
    {
        $files = glob(__DIR__.'/../../translations/fluxx.*.yaml') ?: [];
        self::assertGreaterThanOrEqual(2, \count($files));

        $english = self::keys(__DIR__.'/../../translations/fluxx.en.yaml');
        self::assertNotSame([], $english);

        foreach ($files as $file) {
            self::assertSame($english, self::keys($file), basename($file));
        }
    }

    /**
     * @return list<string> the keys under "switchyard", sorted
     */
    private static function keys(string $file): array
    {
        $messages = Yaml::parseFile($file);
        self::assertIsArray($messages);
        $section = $messages['switchyard'] ?? [];
        self::assertIsArray($section);
        $keys = [];
        $walk = static function (array $node, string $prefix) use (&$walk, &$keys): void {
            foreach ($node as $key => $value) {
                if (\is_array($value)) {
                    $walk($value, $prefix.$key.'.');
                } else {
                    $keys[] = $prefix.$key;
                }
            }
        };
        $walk($section, '');
        sort($keys);

        return $keys;
    }
}
