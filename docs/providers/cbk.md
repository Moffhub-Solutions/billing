# CBK payment gateway provider (scope stub)

Driver key `cbk`, class `Moffhub\Billing\Providers\CbkGatewayProvider`. Status: **not implemented by design.**

CBK is banker to the national and county governments and runs KEPSS (RTGS) and internet banking for MDAs and counties
(https://www.centralbank.go.ke/banking-services/), and regulates payment service providers under the National Payment
System Act 2011. CBK has published no payment gateway API, onboarding process or message format for county revenue
collection, and none was found in public sources (December 2026).

* `driver=sandbox` (`CBK_DRIVER`): deterministic `SBX-CBK-...` charges and status, no network, for demos and routing tests.
* `driver=live` (default): every operation fails closed with "not available", `isConfigured()` is false, no webhook is verified.

Until CBK publishes a gateway, TSA and CBK-account settlement run on bank statements (camt.053, MT940) and bank
host-to-host (docs/BANK_HOST_TO_HOST.md). The provider is offered at checkout only when the sandbox is chosen
explicitly. Replace the operations when CBK issues an interface specification.
