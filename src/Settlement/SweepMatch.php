<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

/** Result of matching one sweep with the statements of its source and target accounts. */
final readonly class SweepMatch
{
    public const string MATCHED = 'matched';

    public const string DIFFERENCE = 'difference';

    public const string MISSING = 'missing';

    public const string PENDING = 'pending';

    public function __construct(
        public string $status,
        public ?StatementEntry $credit,
        public ?StatementEntry $debit,
        public ?string $note,
    ) {}
}
