<?php

declare(strict_types=1);

namespace Moffhub\Billing\Providers\Support;

/**
 * Pesaflow (eCitizen) signing, per the Pesaflow Integration Specification
 * v1.5.0 (4 August 2023, Appendix I), republished at
 * https://nsdcc.go.ke/wp-content/uploads/2025/12/PAYMENT-INTEGRATION-API-DOC.pdf
 *
 *   hash = base64( lowercase-hex( HMAC-SHA256(key, data_string) ) )
 *
 * Published data strings:
 *   checkout secureHash  apiClientID + amountExpected + serviceID + clientIDNumber
 *                        + currency + billRefNumber + billDesc + clientName + secret
 *   status query         api_client_id + ref_no (the Pesaflow invoice number)
 *
 * NOT published: how the IPN `token_hash` is built. notificationString() is an
 * ASSUMPTION (the checkout convention) used only when `notification_auth` is
 * `token_hash`. It is the one function to change when Pesaflow gives the
 * formula at onboarding. By default an IPN is trusted only after the signed
 * status API confirms it.
 */
final class PesaflowSignature
{
    public static function sign(string $data, string $key): string
    {
        return base64_encode(hash_hmac('sha256', $data, $key));
    }

    public static function verify(string $data, string $key, string $signature): bool
    {
        return $key !== '' && $signature !== '' && hash_equals(self::sign($data, $key), trim($signature));
    }

    public static function checkoutString(
        string $apiClientId,
        string $amountExpected,
        string $serviceId,
        string $clientIdNumber,
        string $currency,
        string $billRefNumber,
        string $billDesc,
        string $clientName,
        string $secret,
    ): string {
        return $apiClientId.$amountExpected.$serviceId.$clientIdNumber.$currency.$billRefNumber.$billDesc.$clientName.$secret;
    }

    public static function statusString(string $apiClientId, string $invoiceNumber): string
    {
        return $apiClientId.$invoiceNumber;
    }

    /** ASSUMED, see the class comment. */
    public static function notificationString(string $apiClientId, string $invoiceNumber, string $clientInvoiceRef, string $lastPaymentAmount, string $currency, string $status, string $secret): string
    {
        return $apiClientId.$invoiceNumber.$clientInvoiceRef.$lastPaymentAmount.$currency.$status.$secret;
    }
}
