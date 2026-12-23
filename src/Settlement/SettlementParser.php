<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

/**
 * Reads a payment aggregator's settlement report (eCitizen / Pesaflow).
 *
 * ASSUMED SHAPE: Pesaflow does not publish a settlement file layout (the
 * Pesaflow Integration Specification v1.5.0 covers checkout, status and
 * notifications only; the draft eCitizen Regulations 2026 require settlement
 * with fees disclosed but give no layout). This is the one class to change when
 * a real layout is issued.
 *
 * CSV, header row required, any column order, names case-insensitive:
 *   payment_reference, invoice_number, client_invoice_ref, payment_date,
 *   gross_amount, convenience_fee, net_amount, settlement_batch, settlement_date
 * JSON: {"batch_ref": "...", "settlement_date": "Y-m-d", "net_total": 0.0,
 *   "lines": [{"payment_reference", "invoice_number", "client_invoice_ref",
 *   "payment_date", "gross_amount", "convenience_fee", "net_amount"}]}
 * Amounts in the file are major units (shillings); the result is minor units.
 */
final class SettlementParser
{
    public static function parse(string $content, ?string $batchRef = null, ?string $settlementDate = null): SettlementFile
    {
        $content = trim($content);

        if ($content === '') {
            throw new SettlementException('The settlement file is empty.');
        }

        return str_starts_with($content, '{') || str_starts_with($content, '[')
            ? self::fromJson($content, $batchRef, $settlementDate)
            : self::fromCsv($content, $batchRef, $settlementDate);
    }

    private static function fromJson(string $content, ?string $batchRef, ?string $date): SettlementFile
    {
        $data = json_decode($content, true);

        if (! is_array($data)) {
            throw new SettlementException('The settlement file is not valid JSON.');
        }

        $isList = array_is_list($data);
        $rows = $isList ? $data : ($data['lines'] ?? null);

        if (! is_array($rows)) {
            throw new SettlementException('The settlement JSON has no "lines".');
        }

        $lines = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $lines[] = self::line($row);
            }
        }

        /** @var array<string, mixed> $data */
        $net = $isList ? null : self::money($data, 'net_total', 'net_amount');

        return self::build($lines, $isList ? $batchRef : (self::string($data, 'batch_ref', 'settlement_batch') ?? $batchRef), $isList ? $date : (self::string($data, 'settlement_date') ?? $date), $net);
    }

    private static function fromCsv(string $content, ?string $batchRef, ?string $date): SettlementFile
    {
        $rows = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), preg_split('/\r\n|\n|\r/', $content) ?: []);
        $header = array_map(static fn (?string $h): string => strtolower(trim((string) $h)), array_shift($rows) ?? []);

        if (! in_array('gross_amount', $header, true) && ! in_array('amount', $header, true)) {
            throw new SettlementException('The settlement CSV needs a header row with at least gross_amount.');
        }

        $lines = [];
        $ref = $batchRef;
        $when = $date;

        foreach ($rows as $row) {
            if (count($row) < 2) {
                continue;
            }

            $row = array_pad($row, count($header), '');
            /** @var array<string, mixed> $assoc */
            $assoc = array_combine($header, array_slice($row, 0, count($header)));
            $ref ??= self::string($assoc, 'settlement_batch', 'batch_ref');
            $when ??= self::string($assoc, 'settlement_date');
            $lines[] = self::line($assoc);
        }

        return self::build($lines, $ref, $when, null);
    }

    /** @param array<string, mixed> $row */
    private static function line(array $row): SettlementLine
    {
        $gross = self::money($row, 'gross_amount', 'amount');

        if ($gross === null) {
            throw new SettlementException('A settlement line has no gross_amount.');
        }

        $fee = self::money($row, 'convenience_fee', 'fee') ?? 0;
        $net = self::money($row, 'net_amount', 'net') ?? $gross - $fee;

        return new SettlementLine(
            self::string($row, 'payment_reference'),
            self::string($row, 'invoice_number'),
            self::string($row, 'client_invoice_ref', 'bill_ref_number'),
            self::string($row, 'payment_date', 'paid_at'),
            $gross,
            $fee,
            $net,
        );
    }

    /** @param list<SettlementLine> $lines */
    private static function build(array $lines, ?string $ref, ?string $date, ?int $net): SettlementFile
    {
        if ($lines === []) {
            throw new SettlementException('The settlement file has no payment lines.');
        }

        if ($ref === null || $ref === '') {
            throw new SettlementException('The settlement has no batch reference.');
        }

        $stamp = $date !== null ? strtotime($date) : false;

        return new SettlementFile($ref, date('Y-m-d', $stamp !== false ? $stamp : time()), $net, $lines);
    }

    /** @param array<string, mixed> $data */
    private static function string(array $data, string ...$keys): ?string
    {
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }

            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return int|null minor units
     */
    private static function money(array $data, string ...$keys): ?int
    {
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;

            if (is_string($value)) {
                $value = str_replace(',', '', trim($value));
            }

            if (is_numeric($value)) {
                return (int) round(((float) $value) * 100);
            }
        }

        return null;
    }
}
