<?php

declare(strict_types=1);

namespace Moffhub\Billing\Providers\Support;

/**
 * THE ONE PLACE THE UNIONPAY ACQUIRER CONTRACT IS ASSUMED.
 *
 * UnionPay cards in Kenya are accepted through acquirers, not through the
 * aggregators the package already carries. Research, December 2026:
 *  - UnionPay International lists KCB, Equity Bank, Absa Kenya and Pesapoint
 *    Interswitch as acquiring in Kenya (single-brand cards, numbers starting
 *    62; dual-brand cards are not accepted as UnionPay):
 *    https://www.unionpayintl.com/en/mediaCenter/newsCenter/marketUpdate/6934.shtml
 *  - KCB announced UnionPay e-commerce acceptance:
 *    https://prnewswire.co.uk/news-releases/kcb-bank-and-unionpay-in-a-deal-to-support-e-commerce-payments-302351716.html
 *  - Pesapal's UnionPay partnership (August 2026) covers POS in Tanzania and
 *    Rwanda, not Kenyan e-commerce:
 *    https://www.pesapal.com/blog/pesapal-and-unionpay-international-partner-to-boost-cross-border-payments-and-tourism-in-east-africa
 *  - No primary source shows UnionPay on DPO, Flutterwave or Paystack for
 *    Kenya, so none of the package's providers is claimed to carry it.
 *
 * No acquirer publishes an e-commerce API openly, so this is a generic
 * hosted-checkout contract (create order, order status, signed notification,
 * HMAC-SHA256 over the exact JSON body) that the acquirer's own specification
 * must be mapped onto at onboarding. Only this class changes then. The
 * acquirer's identity is configuration (`acquirer`), not code.
 */
final class UnionPayMapper
{
    /**
     * @return array<string, mixed>
     */
    public static function orderBody(string $merchantId, string $orderRef, int $minor, string $currency, string $returnUrl, string $notifyUrl, ?string $payerName): array
    {
        return [
            'merchant_id' => $merchantId,
            'order_ref' => $orderRef,
            'amount' => $minor,
            'currency' => $currency,
            'card_scheme' => 'unionpay',
            'return_url' => $returnUrl,
            'notify_url' => $notifyUrl,
            'payer_name' => $payerName,
        ];
    }

    /** Normalised status: completed, failed or pending. */
    public static function state(mixed $raw): string
    {
        return match (strtolower(is_scalar($raw) ? (string) $raw : '')) {
            'paid', 'success', 'succeeded', 'completed', 'captured' => 'completed',
            'failed', 'declined', 'cancelled', 'canceled', 'expired', 'reversed' => 'failed',
            default => 'pending',
        };
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array{order_id: string|null, order_ref: string|null, status: mixed, amount: int|null, currency: string|null, reason: string|null, checkout_url: string|null}
     */
    public static function read(array $data): array
    {
        $node = isset($data['data']) && is_array($data['data']) ? $data['data'] : $data;
        $amount = $node['amount'] ?? null;

        return [
            'order_id' => self::string($node['order_id'] ?? null),
            'order_ref' => self::string($node['order_ref'] ?? null),
            'status' => $node['status'] ?? null,
            'amount' => is_int($amount) ? $amount : null,
            'currency' => self::string($node['currency'] ?? null),
            'reason' => self::string($node['reason'] ?? $node['message'] ?? null),
            'checkout_url' => self::string($node['checkout_url'] ?? $data['checkout_url'] ?? null),
        ];
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
