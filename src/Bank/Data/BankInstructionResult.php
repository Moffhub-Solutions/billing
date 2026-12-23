<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Data;

/** What the bank said about one instruction at send time. `status` is a TransferStatus constant. */
final readonly class BankInstructionResult
{
    /**
     * @param  array<string, mixed>  $channelData  rail, message_id, end_to_end_id, bank_reference
     */
    public function __construct(
        public string $reference,
        public string $messageId,
        public string $status,
        public ?string $bankReference = null,
        public ?Rail $rail = null,
        public ?string $failureReason = null,
        public array $channelData = [],
    ) {}

    public function settled(): bool
    {
        return $this->status === TransferStatus::COMPLETED;
    }

    public function failed(): bool
    {
        return $this->status === TransferStatus::FAILED;
    }
}
