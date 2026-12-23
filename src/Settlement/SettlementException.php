<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

use RuntimeException;

/** A settlement file that cannot be read. */
final class SettlementException extends RuntimeException {}
