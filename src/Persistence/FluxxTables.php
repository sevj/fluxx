<?php

declare(strict_types=1);

namespace Fluxx\Persistence;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The names of Fluxx's tables, with the configured prefix (`fluxx.table_prefix`, `fluxx_` by default), for
 * the SQL written by hand. The entities get the same prefix from TablePrefixListener.
 */
final readonly class FluxxTables
{
    public const string DEFAULT_PREFIX = 'fluxx_';

    public function __construct(
        #[Autowire('%fluxx.table_prefix%')]
        private string $prefix = self::DEFAULT_PREFIX,
    ) {
    }

    /**
     * @param string $table the name without its prefix, such as "workflow_run"
     */
    public function name(string $table): string
    {
        return $this->prefix.$table;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }
}
