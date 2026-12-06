<?php

declare(strict_types=1);

namespace Fluxx\Tests\Ui;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Fluxx\Operations\RuntimeInspector;
use Fluxx\Ui\SystemHealth;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class SystemHealthMessengerTableTest extends TestCase
{
    public function testAMissingTransportTableIsNotQueried(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $sql = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if (\is_string($context['sql'] ?? null)) {
                    $this->sql[] = $context['sql'];
                }
            }
        };
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], new Configuration()->setMiddlewares([new Middleware($logger)]));
        $inspector = $this->createStub(RuntimeInspector::class);
        $inspector->method('snapshot')->willReturn([]);
        $health = new SystemHealth($inspector, $connection, sys_get_temp_dir(), 'test');

        $health->current();
        $health->reset();
        $health->current();

        self::assertSame([], array_values(array_filter($logger->sql, static fn (string $sql): bool => str_contains($sql, 'FROM messenger_messages'))));
        self::assertCount(2, array_filter($logger->sql, static fn (string $sql): bool => str_contains($sql, 'sqlite_master')), 'One query per table looked for (transport, migrations), not the list of every table, and only once.');
    }
}
