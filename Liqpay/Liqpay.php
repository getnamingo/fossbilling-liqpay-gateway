<?php

declare(strict_types=1);
/**
 * LiqPay payment gateway module for FOSSBilling (https://fossbilling.org/)
 *
 * Written in 2024 by Taras Kondratyuk (https://namingo.org/)
 *
 * Includes code from Liqpay Payment Module
 * @copyright       Copyright (c) 2014 Liqpay (https://github.com/liqpay/sdk-php)
 * @license         http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 *
 * Includes code from FOSSBilling default modules
 * Copyright 2022-2024 FOSSBilling (https://www.fossbilling.org)
 * Copyright 2011-2021 BoxBilling, Inc.
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

class Payment_Adapter_Liqpay implements FOSSBilling\InjectionAwareInterface
{
    private const CHECKOUT_URL = 'https://www.liqpay.ua/api/3/checkout';
    private const API_VERSION = 7;
    private const CURRENCIES = ['EUR', 'USD', 'UAH'];

    protected ?Pimple\Container $di = null;
    private bool $testMode;
    private string $publicKey;
    private string $privateKey;
    private string $language;

    public function __construct(private array $config)
    {
        $this->testMode = FOSSBilling\Tools::normalizeBoolean($config['test_mode'] ?? false);
        $this->publicKey = trim((string) ($config[$this->testMode ? 'test_pub_key' : 'pub_key'] ?? ''));
        $this->privateKey = trim((string) ($config[$this->testMode ? 'test_priv_key' : 'priv_key'] ?? ''));
        $this->language = $config['language'] ?? 'en';

        if ($this->publicKey === '' || $this->privateKey === ''
            || str_starts_with($this->publicKey, 'sandbox_') !== $this->testMode
            || str_starts_with($this->privateKey, 'sandbox_') !== $this->testMode) {
            throw new Payment_Exception('Configure both LiqPay keys for the selected payment mode.', null, 4001);
        }
        if (!in_array($this->language, ['en', 'uk'], true)) {
            throw new Payment_Exception('Select English or Ukrainian for the LiqPay checkout.', null, 4001);
        }
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'description' => 'Accept one-time payments through LiqPay Checkout.',
            'logo' => [
                'logo' => 'Liqpay/Liqpay.png',
                'height' => '25px',
                'width' => '100px',
            ],
            'form' => [
                'pub_key' => ['text', [
                    'label' => 'Live public key',
                    'required_when' => ['enabled' => true, 'test_mode' => false],
                ]],
                'priv_key' => ['password', [
                    'label' => 'Live private key',
                    'secret' => true,
                    'required_when' => ['enabled' => true, 'test_mode' => false],
                ]],
                'test_pub_key' => ['text', [
                    'label' => 'Sandbox public key',
                    'required_when' => ['enabled' => true, 'test_mode' => true],
                ]],
                'test_priv_key' => ['password', [
                    'label' => 'Sandbox private key',
                    'secret' => true,
                    'required_when' => ['enabled' => true, 'test_mode' => true],
                ]],
                'language' => ['select', [
                    'label' => 'Checkout language',
                    'multiOptions' => ['en' => 'English', 'uk' => 'Ukrainian'],
                ]],
            ],
        ];
    }

    public function getHtml($apiAdmin, int $invoiceId, bool $subscription): string
    {
        $invoice = $this->di['db']->getExistingModelById('Invoice', $invoiceId);
        $invoiceService = $this->di['mod_service']('Invoice');
        $amount = number_format($invoiceService->getTotalWithTax($invoice), 2, '.', '');
        if ($invoice->status !== Model_Invoice::STATUS_UNPAID || (float) $amount <= 0) {
            throw new Payment_Exception('This invoice has no amount payable through LiqPay.');
        }
        if (!in_array($invoice->currency, self::CURRENCIES, true)) {
            throw new Payment_Exception('LiqPay supports payments in UAH, USD and EUR.');
        }

        $invoiceNumber = $invoice->serie . ($invoice->nr ? sprintf('%05d', $invoice->nr) : $invoice->id);
        $data = base64_encode(json_encode([
            'version' => self::API_VERSION,
            'public_key' => $this->publicKey,
            'action' => 'pay',
            'amount' => $amount,
            'currency' => $invoice->currency,
            'description' => __trans('Payment for invoice :number', [':number' => $invoiceNumber]),
            'order_id' => $this->orderPrefix((int) $this->config['gateway_id'], $invoiceId) . bin2hex(random_bytes(16)),
            'language' => $this->language,
            'server_url' => $this->config['notify_url'],
            'result_url' => $this->config['return_url'],
        ], JSON_THROW_ON_ERROR));

        return sprintf(
            '<form method="post" action="%s" accept-charset="utf-8">
                <input type="hidden" name="data" value="%s">
                <input type="hidden" name="signature" value="%s">
                <button type="submit" class="btn btn-primary">%s</button>
            </form>',
            self::CHECKOUT_URL,
            $data,
            $this->sign($data),
            $this->language === 'uk' ? 'Сплатити через LiqPay' : 'Pay with LiqPay',
        );
    }

    public function processTransaction($apiAdmin, int $id, array $data, int $gatewayId): void
    {
        $payload = $data['post']['data'] ?? null;
        $signature = $data['post']['signature'] ?? null;
        if (!is_string($payload) || $payload === '' || !is_string($signature) || !hash_equals($this->sign($payload), $signature)) {
            throw new Payment_Exception('Invalid LiqPay callback signature.', null, 400);
        }

        $json = base64_decode($payload, true);
        $payment = $json === false ? null : json_decode($json, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($payment) || ($payment['public_key'] ?? null) !== $this->publicKey
            || !is_string($payment['status'] ?? null)
            || !preg_match('/\A[a-z_]{1,40}\z/', $payment['status'])) {
            throw new Payment_Exception('Invalid LiqPay callback data.', null, 400);
        }
        $action = $payment['action'] ?? null;
        if ($action !== 'pay' && !($action === 'refund' && $payment['status'] === 'reversed')) {
            throw new Payment_Exception('Unexpected LiqPay callback action.', null, 400);
        }

        $db = $this->di['db'];
        $tx = $db->getExistingModelById('Transaction', $id);
        $invoiceId = (int) $tx->invoice_id;
        $orderId = $payment['order_id'] ?? null;
        $prefix = $this->orderPrefix($gatewayId, $invoiceId);
        if ($invoiceId < 1 || (int) $tx->gateway_id !== $gatewayId || !is_string($orderId)
            || !str_starts_with($orderId, $prefix) || !preg_match('/\A[a-f0-9]{32}\z/', substr($orderId, strlen($prefix)))) {
            throw new Payment_Exception('LiqPay order does not match the invoice and payment gateway.', null, 400);
        }

        try {
            // The shared DB connection lets the invoice lock, settlement and callback commit together.
            $paidInvoice = $db->transaction(fn () => $this->recordPayment($id, $invoiceId, $payment));
        } catch (Payment_Exception $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->di['logger']->error('LiqPay transaction #%s could not be settled: %s', $id, $e->getMessage());
            throw new Payment_Exception('LiqPay payment could not be recorded. Please retry the callback.', null, 500);
        }

        if ($paidInvoice instanceof Model_Invoice) {
            $this->finishInvoicePayment($paidInvoice);
        }
    }

    private function recordPayment(int $id, int $invoiceId, array $payment): ?Model_Invoice
    {
        $db = $this->di['db'];
        if (!$this->di['dbal']->fetchOne('SELECT id FROM invoice WHERE id = ? FOR UPDATE', [$invoiceId])) {
            throw new Payment_Exception('LiqPay invoice was not found.', null, 404);
        }
        $tx = $db->getExistingModelById('Transaction', $id);
        if ($tx->status === Model_Transaction::STATUS_PROCESSED) {
            return null;
        }

        $status = $payment['status'];
        $providerId = $payment['liqpay_order_id'] ?? $payment['payment_id'] ?? null;
        $validProviderId = (is_string($providerId) || is_int($providerId))
            && preg_match('/\A[A-Za-z0-9_-]{1,255}\z/', (string) $providerId);
        $tx->txn_id = $validProviderId ? (string) $providerId : null;
        $tx->txn_status = $status;
        $tx->type = Payment_Transaction::TXTYPE_PAYMENT;
        $tx->status = Model_Transaction::STATUS_PROCESSED;
        $tx->updated_at = date('Y-m-d H:i:s');
        $tx->error = null;
        $tx->error_code = null;

        $invoice = null;
        if ($status === 'success' || ($status === 'sandbox' && $this->testMode)) {
            $invoice = $this->settlePayment($tx, $payment);
        } elseif ($status === 'reversed') {
            $tx->type = Payment_Transaction::TXTYPE_REFUND;
            $tx->note = 'LiqPay reported a reversal. Reconcile it in LiqPay and FOSSBilling.';
        } elseif (in_array($status, ['failure', 'error', 'sandbox'], true)) {
            $tx->status = Model_Transaction::STATUS_ERROR;
            $tx->error = 'LiqPay reported an unsuccessful payment.';
        }

        $db->store($tx);

        return $invoice;
    }

    private function settlePayment(Model_Transaction $tx, array $payment): ?Model_Invoice
    {
        $db = $this->di['db'];
        $invoice = $db->getExistingModelById('Invoice', $tx->invoice_id);
        $invoiceService = $this->di['mod_service']('Invoice');
        $amount = $payment['amount'] ?? null;
        $expected = number_format($invoiceService->getTotalWithTax($invoice), 2, '.', '');
        $currency = $payment['currency'] ?? null;
        if ($tx->txn_id === null || !is_numeric($amount) || !is_finite((float) $amount) || (float) $amount <= 0
            || round((float) $amount, 2) !== (float) $amount || number_format((float) $amount, 2, '.', '') !== $expected
            || $currency !== $invoice->currency || !in_array($currency, self::CURRENCIES, true)) {
            throw new Payment_Exception('LiqPay payment ID, amount or currency does not match the invoice.', null, 400);
        }

        $duplicate = $db->findOne(
            'Transaction',
            'invoice_id = ? AND gateway_id = ? AND txn_id = ? AND txn_status IN (?, ?) AND status IN (?, ?) AND id != ?',
            [$invoice->id, $tx->gateway_id, $tx->txn_id, 'success', 'sandbox', Model_Transaction::STATUS_PROCESSED, 'succeeded', $tx->id],
        );
        if ($duplicate instanceof Model_Transaction) {
            $tx->note = 'Duplicate LiqPay notification. See transaction #' . $duplicate->id . '.';

            return null;
        }

        $tx->amount = $expected;
        $tx->currency = $currency;
        $reversal = $db->findOne(
            'Transaction',
            'invoice_id = ? AND gateway_id = ? AND txn_id = ? AND txn_status = ? AND status = ?',
            [$invoice->id, $tx->gateway_id, $tx->txn_id, 'reversed', Model_Transaction::STATUS_PROCESSED],
        );
        if ($reversal instanceof Model_Transaction) {
            $tx->status = Model_Transaction::STATUS_ERROR;
            $tx->error = 'LiqPay has already reported a reversal for this payment. Reconcile the payment manually.';

            return null;
        }

        if ($invoice->status !== Model_Invoice::STATUS_UNPAID) {
            $tx->status = Model_Transaction::STATUS_ERROR;
            $tx->error = 'LiqPay captured a payment for an invoice that is no longer unpaid. Reconcile the payment manually.';

            return null;
        }

        // Ordinary invoices are paid directly. Deposit invoices fund the client's balance.
        if ($invoiceService->isInvoiceTypeDeposit($invoice)) {
            $transactionService = $this->di['mod_service']('Invoice', 'Transaction');
            $transactionService->debitTransaction($tx);
        }
        $invoice->gateway_id = $tx->gateway_id;
        $invoiceService->markAsPaid($invoice, false, false, true);

        return $invoice;
    }

    private function finishInvoicePayment(Model_Invoice $invoice): void
    {
        // Notify and run provisioning after the financial transaction has committed.
        $this->di['events_manager']->fire(['event' => 'onAfterAdminInvoicePaymentReceived', 'params' => ['id' => $invoice->id]]);
        $invoiceItems = $this->di['db']->find('InvoiceItem', 'invoice_id = ?', [$invoice->id]);
        $invoiceItemService = $this->di['mod_service']('Invoice', 'InvoiceItem');
        foreach ($invoiceItems as $item) {
            try {
                $invoiceItemService->executeTask($item);
            } catch (Exception $e) {
                $this->di['logger']->warning($e->getMessage());
            }
        }
    }

    private function orderPrefix(int $gatewayId, int $invoiceId): string
    {
        return sprintf('fossbilling-%d-%d-', $gatewayId, $invoiceId);
    }

    private function sign(string $data): string
    {
        return base64_encode(hash('sha3-256', $this->privateKey . $data . $this->privateKey, true));
    }
}
