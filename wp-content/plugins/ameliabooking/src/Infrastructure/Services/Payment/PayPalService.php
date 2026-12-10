<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Services\Payment;

use AmeliaBooking\Domain\Services\Payment\AbstractPaymentService;
use AmeliaBooking\Domain\Services\Payment\PaymentServiceInterface;
use AmeliaBooking\Infrastructure\Services\PayPal\PayPalClient;
use AmeliaBooking\Infrastructure\Services\PayPal\PayPalResponse;
use Exception;

/**
 * Class PayPalService
 */
class PayPalService extends AbstractPaymentService implements PaymentServiceInterface
{
    /**
     * Cached client instance
     *
     * @var PayPalClient|null
     */
    private ?PayPalClient $client = null;

    /**
     * Build (or return the cached) PayPalClient for the current settings.
     */
    private function getClient(): PayPalClient
    {
        if ($this->client === null) {
            $payPalSettings = $this->settingsService->getCategorySettings('payments')['payPal'];
            $sandboxMode    = (bool)$payPalSettings['sandboxMode'];

            $this->client = new PayPalClient(
                $sandboxMode ? $payPalSettings['testApiClientId'] : $payPalSettings['liveApiClientId'],
                $sandboxMode ? $payPalSettings['testApiSecret']   : $payPalSettings['liveApiSecret'],
                $sandboxMode
            );
        }

        return $this->client;
    }

    /**
     * Create a PayPal order and return a response object.
     *
     * @param array $data
     * @param array $transfers
     *
     * @return PayPalResponse
     * @throws Exception
     */
    public function execute($data, &$transfers)
    {
        $currency = $this->settingsService->getCategorySettings('payments')['currency'];

        try {
            $response = $this->getClient()->createOrder(
                [
                    'amount'      => $data['amount'],
                    'currency'    => $currency,
                    'returnUrl'   => $data['returnUrl'],
                    'cancelUrl'   => $data['cancelUrl'],
                    'description' => !empty($data['description']) ? $data['description'] : '',
                ]
            );
        } catch (Exception $e) {
            $this->logger->error(
                'PayPal order creation failed',
                ['gateway' => 'paypal', 'exception' => $e]
            );

            throw $e;
        }

        $payPalResponse = new PayPalResponse($response);

        if (!$payPalResponse->isSuccessful()) {
            $this->logger->error(
                'PayPal order creation failed',
                [
                    'gateway' => 'paypal',
                    'message' => $payPalResponse->getMessage(),
                ]
            );
        }

        return $payPalResponse;
    }

    /**
     * Capture an approved PayPal order (called after the buyer approves).
     *
     * The order amount and currency are checked against the expected amount before capturing,
     * and the capture itself must be COMPLETED for the expected amount. Any other outcome is
     * returned as an unsuccessful response, so the payment is never recorded as paid.
     *
     * @param array $data
     *
     * @throws Exception
     */
    public function complete($data): PayPalResponse
    {
        $orderId  = isset($data['transactionReference']) ? (string)$data['transactionReference'] : '';
        $currency = (string)$this->settingsService->getCategorySettings('payments')['currency'];
        $expected = isset($data['amount']) && is_numeric($data['amount']) ? (float)$data['amount'] : null;

        if ($expected === null || $expected <= 0) {
            return $this->rejectCapture($orderId, 'Expected payment amount is missing');
        }

        if ($orderId === '') {
            return $this->rejectCapture($orderId, 'PayPal order id is missing');
        }

        try {
            $order = $this->getClient()->getOrder($orderId);
        } catch (Exception $e) {
            $this->logger->error(
                'PayPal order lookup failed',
                ['gateway' => 'paypal', 'exception' => $e]
            );

            throw $e;
        }

        $orderResponse = new PayPalResponse($order);

        if (!$orderResponse->isSuccessful()) {
            $this->logger->error(
                'PayPal order lookup failed',
                ['gateway' => 'paypal', 'message' => $orderResponse->getMessage()]
            );

            return $orderResponse;
        }

        $units = !empty($order['purchase_units']) && is_array($order['purchase_units']) ? $order['purchase_units'] : [];

        if (
            count($units) !== 1 ||
            !$this->isExpectedAmount(!empty($units[0]['amount']) ? $units[0]['amount'] : [], $expected, $currency)
        ) {
            return $this->rejectCapture($orderId, 'Order amount does not match the booking amount');
        }

        try {
            $response = $this->getClient()->captureOrder($orderId);
        } catch (Exception $e) {
            $this->logger->error(
                'PayPal order capture failed',
                ['gateway' => 'paypal', 'exception' => $e]
            );

            throw $e;
        }

        $payPalResponse = new PayPalResponse($response);

        if (!$payPalResponse->isSuccessful()) {
            $this->logger->error(
                'PayPal order capture failed',
                [
                    'gateway' => 'paypal',
                    'message' => $payPalResponse->getMessage(),
                ]
            );

            return $payPalResponse;
        }

        $captures = !empty($response['purchase_units'][0]['payments']['captures']) &&
            is_array($response['purchase_units'][0]['payments']['captures'])
            ? $response['purchase_units'][0]['payments']['captures']
            : [];

        if (count($captures) !== 1) {
            return $this->rejectCapture($orderId, 'Unexpected number of captures');
        }

        $captureStatus = !empty($captures[0]['status']) ? (string)$captures[0]['status'] : '';

        if ($captureStatus !== 'COMPLETED') {
            // PENDING captures may still settle later, DECLINED/FAILED never will; neither is paid now.
            return $this->rejectCapture($orderId, 'Capture status is ' . ($captureStatus ?: 'unknown'));
        }

        if (!$this->isExpectedAmount(!empty($captures[0]['amount']) ? $captures[0]['amount'] : [], $expected, $currency)) {
            return $this->rejectCapture($orderId, 'Captured amount does not match the booking amount');
        }

        return $payPalResponse;
    }

    /**
     * Whether a PayPal amount object ({currency_code, value}) equals the expected amount and currency.
     *
     * @param array<string, mixed> $amount
     */
    private function isExpectedAmount(array $amount, float $expected, string $currency): bool
    {
        if (!isset($amount['value'], $amount['currency_code']) || !is_numeric($amount['value'])) {
            return false;
        }

        // Same formatting as PayPalClient::createOrder, so the order we created always matches.
        return strtoupper((string)$amount['currency_code']) === strtoupper($currency) &&
            PayPalClient::formatAmount((float)$amount['value'], $currency) === PayPalClient::formatAmount($expected, $currency);
    }

    /**
     * Log a rejected capture and return an unsuccessful response for it.
     */
    private function rejectCapture(string $orderId, string $reason): PayPalResponse
    {
        $this->logger->error(
            'PayPal payment rejected',
            ['gateway' => 'paypal', 'orderId' => $orderId, 'reason' => $reason]
        );

        return new PayPalResponse(
            ['_http_code' => 422, 'id' => $orderId, 'message' => 'PayPal payment could not be verified']
        );
    }

    /**
     * Create an order and return its approval link for a redirect-based flow.
     *
     * @param array $data
     *
     * @throws Exception
     */
    public function getPaymentLink($data): array
    {
        $transfers = [];

        $response = $this->execute($data, $transfers);

        if ($response->isSuccessful()) {
            $approveUrl = $response->getRedirectUrl();

            if ($approveUrl) {
                return ['link' => $approveUrl, 'status' => 200, 'orderId' => $response->getTransactionReference()];
            }
        }

        return ['message' => $response->getMessage(), 'status' => $response->getCode()];
    }

    /**
     * Refund a captured PayPal order (full or partial).
     *
     * @param array $data
     *
     * @throws Exception
     */
    public function refund($data): array
    {
        $payment = $this->getTransaction($data['id']);

        if ($payment) {
            $captureId = !empty($payment['purchase_units'][0]['payments']['captures'][0]['id'])
                ? $payment['purchase_units'][0]['payments']['captures'][0]['id']
                : null;

            if (!$captureId) {
                return ['error' => 'No capture found for this PayPal order'];
            }

            // A refund must be in the currency of the capture, which may differ from the current setting.
            $currency = !empty($payment['purchase_units'][0]['payments']['captures'][0]['amount']['currency_code'])
                ? (string)$payment['purchase_units'][0]['payments']['captures'][0]['amount']['currency_code']
                : (string)$this->settingsService->getCategorySettings('payments')['currency'];

            $refundData = ['currency' => $currency];

            if (!empty($data['amount'])) {
                $refundData['amount'] = $data['amount'];
            }

            try {
                $response = new PayPalResponse($this->getClient()->refundCapture($captureId, $refundData));
            } catch (Exception $e) {
                $this->logger->error(
                    'PayPal refund failed',
                    ['gateway' => 'paypal', 'exception' => $e]
                );

                throw $e;
            }

            if (!$response->isSuccessful()) {
                $this->logger->error(
                    'PayPal refund failed',
                    ['gateway' => 'paypal', 'message' => $response->getMessage()]
                );
            }

            return ['error' => !$response->isSuccessful() ? $response->getMessage() ?: 'Refund failed' : false];
        }

        return ['error' => true];
    }

    /**
     * Return the total payment amount for a given PayPal order.
     *
     * @param string     $id
     * @param array|null $transfers
     *
     * @return string|null
     * @throws Exception
     */
    public function getTransactionAmount($id, $transfers)
    {
        $transaction = $this->getTransaction($id);

        if (!$transaction) {
            return null;
        }

        return !empty($transaction['purchase_units'][0]['amount']['value'])
            ? $transaction['purchase_units'][0]['amount']['value']
            : null;
    }

    /**
     * Fetch raw order data from PayPal.
     *
     * @throws Exception
     */
    private function getTransaction(string $id): ?array
    {
        $response = $this->getClient()->getOrder($id);

        return isset($response['_http_code']) && $response['_http_code'] === 200 ? $response : null;
    }
}
