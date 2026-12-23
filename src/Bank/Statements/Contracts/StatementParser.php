<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Statements\Contracts;

use Moffhub\Billing\Bank\Statements\Data\Statement;
use Moffhub\Billing\Bank\Statements\Exceptions\StatementParseException;

interface StatementParser
{
    /** The format key: mt940, camt053 or csv. */
    public function format(): string;

    /** Whether the contents look like this format (used for auto-detection). */
    public function supports(string $contents): bool;

    /**
     * @return list<Statement>
     *
     * @throws StatementParseException
     */
    public function parse(string $contents): array;
}
