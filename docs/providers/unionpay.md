# UnionPay (acquirer) provider

Driver key `unionpay`, class `Moffhub\Billing\Providers\UnionPayProvider`. China UnionPay card acceptance through a
Kenyan acquirer's hosted checkout.

## Who carries UnionPay in Kenya (research, December 2026)

* UnionPay International lists KCB, Equity Bank, Absa Kenya and Pesapoint Interswitch as acquiring in Kenya (single
  brand cards starting 62; dual-brand cards are not accepted as UnionPay):
  https://www.unionpayintl.com/en/mediaCenter/newsCenter/marketUpdate/6934.shtml
* KCB announced UnionPay e-commerce acceptance:
  https://prnewswire.co.uk/news-releases/kcb-bank-and-unionpay-in-a-deal-to-support-e-commerce-payments-302351716.html
* Pesapal's UnionPay partnership (August 2026) is POS in Tanzania and Rwanda, not Kenyan e-commerce:
  https://www.pesapal.com/blog/pesapal-and-unionpay-international-partner-to-boost-cross-border-payments-and-tourism-in-east-africa
* No primary source shows UnionPay on DPO, Flutterwave or Paystack in Kenya, so the package's Pesapal, Flutterwave
  and Paystack drivers are **not** claimed to accept it. Check each aggregator's supported-card page at onboarding.

## Contract (generic, mapped at onboarding, never run against an acquirer)

`POST {base_url}/v1/orders` (JSON, `X-Signature` = hex HMAC-SHA256 of the body, `X-Merchant-Id`) answering `order_id`
and `checkout_url`; `GET {base_url}/v1/orders/{id}`; signed notification with `X-Signature` over the exact body. All
in `Providers\Support\UnionPayMapper`. No refund call: refunds are made in the acquirer portal (`refund()` fails closed).
A valid notification signature settles inline; otherwise the controller confirms through the order status.

## Config (`billing.providers.unionpay`) and env

`UNIONPAY_DRIVER`, `UNIONPAY_BASE_URL` (https), `UNIONPAY_MERCHANT_ID`, `UNIONPAY_SIGNING_SECRET`,
`UNIONPAY_ACQUIRER` (kcb, equity, absa, interswitch, other: informational), `UNIONPAY_CALLBACK_URL`. Webhook route
`{prefix}/unionpay`. Sandbox: `driver=sandbox`, deterministic `SBX-UPI-...` orders with a `sandbox.invalid` checkout URL.

## Needs

An acquirer merchant agreement with UnionPay enabled, the acquirer's API host, merchant id and signing secret, and the
acquirer's real API specification to map into `UnionPayMapper`.
