<?php

declare(strict_types=1);

namespace Plugin\jtl_payrexx\Webhook;

use Exception;
use JTL\Checkout\Bestellung;
use Payrexx\Models\Response\Transaction;
use Plugin\jtl_payrexx\Service\OrderService;
use Plugin\jtl_payrexx\Service\WebhookOrderService;
use Plugin\jtl_payrexx\Util\LoggerUtil;

class Dispatcher
{
    /**
     * @var PayrexxApiService
     */
    private $payrexxApiService;

    /**
     * @var orderService
     */
    private $orderService;

    /**
     *  @var array $data
     */
    private $data;

    /**
     * @param $payrexxApiService
     */
    public function __construct($payrexxApiService)
    {
        $this->payrexxApiService = $payrexxApiService;
        $this->orderService = new OrderService();
        $this->data = $_POST;
    }

    /**
     * @return void
     * @throws \Exception
     */
    public function processWebhookResponse()
    {
        try {
            if (empty($this->data)) {
                $this->sendResponse('Webhook data incomplete');
            }
            LoggerUtil::addLog("Payrexx:processWebhookResponse() started", $this->data);
            if (empty($this->data['transaction']['id'])) {
                $this->sendResponse('Webhook data incomplete');
            }
            if (!isset($this->data['transaction']['status'])) {
                $this->sendResponse('Missing transaction status');
            }
            LoggerUtil::addLog(
                "Payrexx:processWebhookResponse(), process getPayrexxTransaction()",
                $this->data
            );
            $transaction = $this->payrexxApiService->getPayrexxTransaction(
                (int) $this->data['transaction']['id']
            );
            LoggerUtil::addLog("Payrexx:processWebhookResponse(), process getPayrexxTransaction() finished");

            if (!$transaction) {
                $this->sendResponse('Transactions not found');
            }
            if ($transaction->getStatus() !== $this->data['transaction']['status']) {
                $this->sendResponse('Fraudulent transaction status');
            }

            // The order comes from the fetched transaction, and the transaction must belong to a gateway stored
            // for that order. The posted gateway id is only the key to look that gateway up.
            $referenceId = $this->getReferenceIdByTransaction($transaction);
            $gatewayId = (int) ($this->data['transaction']['invoice']['paymentRequestId'] ?? 0);
            if (empty($referenceId)) {
                $this->sendResponse('Webhook data incomplete');
            }
            LoggerUtil::addLog(
                "Payrexx:processWebhookResponse(), process getOrderGatewayId(): " . $referenceId,
                $this->data
            );
            $verify = $this->orderService->getOrderGatewayId($referenceId, $gatewayId);
            LoggerUtil::addLog("Payrexx:processWebhookResponse(), process getOrderGatewayId() finished");
            if (!$verify) {
                $this->sendVerificationFailed($transaction, $referenceId);
            }
            // Payrexx only retries failed webhooks, so a gateway that cannot be fetched must not end with a 200
            $gateway = $this->payrexxApiService->getPayrexxGateway($gatewayId);
            if (!$gateway) {
                LoggerUtil::addLog('Payrexx:processWebhookResponse(), gateway not found: ' . $gatewayId);
                $this->sendResponse('Gateway not found', [], 500);
            }
            if (!$this->payrexxApiService->isTransactionOfGateway($gateway, (int) $transaction->getId())) {
                LoggerUtil::addLog(
                    'Payrexx:processWebhookResponse(), transaction ' . $transaction->getId()
                        . ' does not belong to a gateway of order ' . $referenceId
                );
                $this->sendVerificationFailed($transaction, $referenceId);
            }
            $order = null;
            LoggerUtil::addLog(
                "Payrexx:processWebhookResponse(), process getOrderInfoByReference(): " . $referenceId,
            );
            $orderInfo = $this->orderService->getOrderInfoByReference($referenceId);
            LoggerUtil::addLog("Payrexx:processWebhookResponse(), process getOrderInfoByReference() finished");
            $webhookOrderService = new WebhookOrderService($this->orderService);
            if ($orderInfo !== null) {
                $order = new Bestellung((int)$orderInfo->order_id);
            } elseif ($transaction->getStatus() === Transaction::CONFIRMED) {
                // The shopper's session expires, so the order cannot wait for the return to the success page
                $order = $webhookOrderService->createOrderFromPaymentSession(
                    $gateway,
                    $referenceId
                );
            }
            if ($order !== null && $order->kBestellung) {
                // The shopper's return books the same payment under this lock
                if (!$webhookOrderService->lockBooking($gatewayId)) {
                    LoggerUtil::addLog('Payrexx:processWebhookResponse(), payment is locked: ' . $referenceId);
                    $this->sendResponse('Payment is processed by another request', [], 500);
                }
                LoggerUtil::addLog(
                    "Payrexx:processWebhookResponse(), Process handleTransactionStatus(): " .  $order->cBestellNr,
                    $this->data
                );
                $this->orderService->handleTransactionStatus(
                    $order,
                    $transaction->getStatus(),
                    $transaction->getUuid(),
                    $transaction->getInvoice()['currencyAlpha3'],
                    (int) $transaction->getInvoice()['totalAmount'],
                    $this->payrexxApiService->getConfirmedAmount($gateway)
                );
            } else {
                LoggerUtil::addLog(
                    "Payrexx:processWebhookResponse(), Webhook received before creating order: " . $referenceId,
                    $this->data
                );
                // Payrexx only retries failed webhooks and the order is created when the shopper returns
                $responseCode = $transaction->getStatus() === Transaction::CONFIRMED ? 500 : 200;
                $this->sendResponse(
                    'Webhook received before order creation, Order will be created on the success page. '
                        . 'Order Number is ' . $referenceId,
                    [],
                    $responseCode
                );
            }
            $this->sendResponse('Webhook processed successfully!');
        } catch (Exception $e) {
            // The order can exist already, so Payrexx must retry booking the payment
            $this->sendResponse('Error: ' . json_encode($e->getMessage()), [], 500);
        }
    }

    /**
     * The gateway sets the order number or hash as referenceId. The API returns it at the top level and in the
     * invoice, depending on the transaction type.
     */
    private function getReferenceIdByTransaction(Transaction $transaction): string
    {
        $referenceId = (string) $transaction->getReferenceId();
        if ($referenceId === '') {
            $referenceId = (string) ($transaction->getInvoice()['referenceId'] ?? '');
        }
        return $referenceId;
    }

    /**
     * Payrexx only retries failed webhooks, so a payment or refund for an order of this shop must not end with a 200.
     * Webhooks of other shops or channels of the same Payrexx instance keep the 200 and do not show up as failed.
     */
    private function sendVerificationFailed(Transaction $transaction, string $referenceId): void
    {
        $moneyStatuses = [
            Transaction::CONFIRMED,
            Transaction::REFUNDED,
            Transaction::PARTIALLY_REFUNDED,
        ];
        $responseCode = 200;
        if (
            in_array($transaction->getStatus(), $moneyStatuses, true)
            && $this->isReferenceOfShop($referenceId)
        ) {
            $responseCode = 500;
        }
        LoggerUtil::addLog(
            'Payrexx:processWebhookResponse(), verification failed: ' . $referenceId
                . ', status ' . $transaction->getStatus() . ', response ' . $responseCode
        );
        $this->sendResponse('Verification failed', [], $responseCode);
    }

    private function isReferenceOfShop(string $referenceId): bool
    {
        if ($this->orderService->isGatewayReference($referenceId)) {
            return true;
        }
        $webhookOrderService = new WebhookOrderService($this->orderService);
        return $webhookOrderService->getOrderByNumber($referenceId) !== null;
    }

    /**
     * Returns webhook response.
     *
     * @param string $message success or error message.
     * @param array $data response data.
     * @param string|int $responseCode response code.
     */
    private function sendResponse($message, $data = [], $responseCode = 200)
    {
        $response['message'] = $message;
        if (!empty($data)) {
            $response['data'] = $data;
        }
        // Webhook responses never need cookies, least of all the restored session of a shopper
        header_remove('Set-Cookie');
        http_response_code($responseCode);
        echo json_encode($response);
        die;
    }
}
