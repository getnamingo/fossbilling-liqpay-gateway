# LiqPay for FOSSBilling

[LiqPay Checkout](https://www.liqpay.ua/en/doc/api/internet_acquiring/checkout) for one-time invoice and account deposit payments in FOSSBilling 0.8.9. Supported currencies are UAH, USD and EUR.

## Installation

Copy the `Liqpay` directory into `library/Payment/Adapter/` under your FOSSBilling installation. The resulting directory contains `Liqpay.php` and `Liqpay.png`.

```bash
git clone https://github.com/getnamingo/fossbilling-liqpay-gateway.git
cp -R fossbilling-liqpay-gateway/Liqpay /path/to/fossbilling/library/Payment/Adapter/
```

You can also download the [repository ZIP](https://github.com/getnamingo/fossbilling-liqpay-gateway/archive/refs/heads/main.zip) and copy the `Liqpay` directory from the extracted archive.

## Configuration

1. In FOSSBilling, go to **System → Payment gateways → New Payment Gateway** and install **Liqpay**.
2. Enable the gateway and one-time payments. Select the currencies enabled for your LiqPay merchant account and set the checkout language.
3. For live payments, turn off **Test mode** and enter the live public and private keys. To test on a staging installation, turn on **Test mode** and enter both `sandbox_` keys. Use the [LiqPay test card details](https://www.liqpay.ua/en/doc/api/testing) to complete a checkout.
4. Ensure LiqPay can reach the HTTPS `ipn.php` endpoint. The adapter sends the invoice-specific callback URL to LiqPay with every checkout. A signed server callback confirms payment.

## Upgrading an existing installation

Rotate any private keys used by an earlier version before enabling the updated gateway. The old checkout included the private key in the form data. Reconcile any already submitted checkouts in LiqPay before rotating keys. Start new checkouts from FOSSBilling after the upgrade.

LiqPay reversals and distinct payments received for an already paid or canceled invoice require manual reconciliation. Check the transaction record in FOSSBilling and confirm the amount in LiqPay.

## Licensing
This extension is licensed under the Apache 2.0 license. See the [LICENSE](LICENSE) file for more information.

## Disclaimer
This extension is not affiliated with LiqPay in any way.
