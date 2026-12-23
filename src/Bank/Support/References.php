<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Support;

/**
 * The identifiers a pain.001 carries, derived from the platform reference.
 *
 * ISO 20022 caps MsgId, PmtInfId and EndToEndId at 35 characters, and the
 * backbone's payout reference is a 36 character UUID. A UUID is therefore sent
 * as its 32 hex digits and turned back into a UUID when a status report or a
 * debit notification names it. Every id is derived, never random, so a retried
 * payout carries the same ids and the bank's duplicate check refuses it.
 */
final class References
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public static function endToEnd(string $reference): string
    {
        if (preg_match(self::UUID, $reference) === 1) {
            return strtoupper(str_replace('-', '', $reference));
        }

        $clean = (string) preg_replace('/[^A-Za-z0-9\-]/', '', $reference);

        // Too long, or changed by the cleaning: a stable digest instead.
        if ($clean === '' || strlen($clean) > 35 || $clean !== $reference) {
            return strtoupper(substr(hash('sha256', $reference), 0, 32));
        }

        return $clean;
    }

    public static function messageId(string $reference): string
    {
        return 'PO'.substr(self::endToEnd($reference), 0, 33);
    }

    /**
     * The platform reference an end-to-end id came from: the UUID form of 32
     * hex digits, anything else unchanged.
     */
    public static function platformReference(string $endToEndId): string
    {
        $id = trim($endToEndId);

        if (preg_match('/^[0-9A-Fa-f]{32}$/', $id) === 1) {
            $hex = strtolower($id);

            return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
        }

        return $id;
    }
}
