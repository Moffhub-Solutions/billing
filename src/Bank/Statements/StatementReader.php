<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Statements;

use Moffhub\Billing\Bank\Statements\Contracts\StatementParser;
use Moffhub\Billing\Bank\Statements\Data\Statement;
use Moffhub\Billing\Bank\Statements\Exceptions\StatementParseException;
use Moffhub\Billing\Bank\Statements\Parsers\Camt053Parser;
use Moffhub\Billing\Bank\Statements\Parsers\CsvStatementParser;
use Moffhub\Billing\Bank\Statements\Parsers\Mt940Parser;

/**
 * Entry point: read a statement file in a named format, or detect it.
 *
 *   $statements = (new StatementReader)->read($contents);           // detect
 *   $statements = (new StatementReader)->read($contents, 'mt940');  // explicit
 *
 * Framework-free on purpose (it lives in moffhub/billing).
 */
final class StatementReader
{
    public const array FORMATS = ['mt940', 'camt053', 'csv'];

    /** @var list<StatementParser> */
    private array $parsers;

    /**
     * @param  array<string, list<string>>  $csvHeaders  header overrides for the CSV parser
     */
    public function __construct(array $csvHeaders = [], ?string $csvAccountIdentifier = null)
    {
        $this->parsers = [
            new Camt053Parser,
            new Mt940Parser,
            new CsvStatementParser($csvHeaders, $csvAccountIdentifier),
        ];
    }

    /**
     * @return list<Statement>
     *
     * @throws StatementParseException
     */
    public function read(string $contents, ?string $format = null): array
    {
        return $this->parser($contents, $format)->parse($contents);
    }

    public function detect(string $contents): ?string
    {
        foreach ($this->parsers as $parser) {
            if ($parser->supports($contents)) {
                return $parser->format();
            }
        }

        return null;
    }

    private function parser(string $contents, ?string $format): StatementParser
    {
        $format = $format !== null && $format !== '' && $format !== 'auto' ? $format : $this->detect($contents);

        foreach ($this->parsers as $parser) {
            if ($parser->format() === $format) {
                return $parser;
            }
        }

        throw StatementParseException::because((string) ($format ?? 'unknown'), 'the format is not recognised. Use MT940, CAMT.053 or CSV.');
    }
}
