<?php

namespace Plugin\jtl_payrexx\Service;

use JTL\Checkout\Bestellung;
use JTL\Checkout\Zahlungsart;
use JTL\DB\ReturnType;
use JTL\Plugin\Payment\Method;
use JTL\Shop;
use Payrexx\Models\Response\Transaction;
use Plugin\jtl_payrexx\Util\LoggerUtil;
use stdClass;

class OrderService
{
    public function setPaymentGatewayId(
        ?int $orderId,
        int $gatewayId,
        ?string $orderHash,
        ?string $paymentSessionId = null
    ): void {
        $payrexxPayment = new stdClass();
        $payrexxPayment->gateway_id = $gatewayId;
        $payrexxPayment->created_at = date('Y-m-d H:i:s');
        if ($orderId) {
            $payrexxPayment->order_id = (int) $orderId;
        }
        if ($orderHash) {
            $payrexxPayment->order_hash = $orderHash;
        }
        if ($paymentSessionId) {
            $payrexxPayment->payment_session_id = $paymentSessionId;
        }

        Shop::Container()->getDB()->insert('plugin_jtl_payrexx_payments', $payrexxPayment);
    }

    /**
     * The payment session (tzahlungsession.cZahlungsID) of a gateway created before the order
     */
    public function getPaymentSessionId(int $gatewayId, string $referenceId): string
    {
        $result = Shop::Container()->getDB()->queryPrepared(
            'SELECT `payment_session_id`
                FROM `plugin_jtl_payrexx_payments`
                WHERE `gateway_id` = :gatewayId
                    AND `order_hash` = :referenceId
                    AND `payment_session_id` IS NOT NULL
                ORDER BY `id` DESC
                LIMIT 1',
            [
                ':gatewayId' => $gatewayId,
                ':referenceId' => $referenceId,
            ],
            ReturnType::SINGLE_OBJECT
        );
        return is_object($result) ? (string) $result->payment_session_id : '';
    }

    public function getOrderGatewayId(string|int $orderId, int $gatewayId): int
    {
        $info = Shop::Container()->getDB()->queryPrepared(
            'SELECT `gateway_id`, `order_id`
                FROM `plugin_jtl_payrexx_payments`
                WHERE (`order_id` = :shopOrderId OR `order_hash` = :shopOrderId) AND `gateway_id` = :gatewayId',
            [
                ':shopOrderId' => $orderId,
                ':gatewayId' => $gatewayId
            ],
            ReturnType::SINGLE_OBJECT
        );
        return $info?->gateway_id ?? 0;
    }

    /**
     * The latest gateway of an order, or of a payment session whose order is not created yet
     */
    public function getLatestGatewayId(int $orderId, string $paymentSessionId): int
    {
        $conditions = [];
        $params = [];
        if ($orderId > 0) {
            $conditions[] = '`order_id` = :orderId';
            $params[':orderId'] = $orderId;
        }
        if ($paymentSessionId !== '') {
            $conditions[] = '`payment_session_id` = :paymentSessionId';
            $params[':paymentSessionId'] = $paymentSessionId;
        }
        if ($conditions === []) {
            return 0;
        }
        $result = Shop::Container()->getDB()->queryPrepared(
            'SELECT `gateway_id`
                FROM `plugin_jtl_payrexx_payments`
                WHERE ' . implode(' OR ', $conditions) . '
                ORDER BY `id` DESC
                LIMIT 1',
            $params,
            ReturnType::SINGLE_OBJECT
        );
        return is_object($result) ? (int) $result->gateway_id : 0;
    }

    public function handleTransactionStatus(
        Bestellung $order,
        string $status,
        string $uuid = '',
        string $currency = '',
        int $amount = 0,
        int $confirmedAmount = 0
    ): void {
        $orderNewStatus = '';
        switch ($status) {
            case Transaction::WAITING:
                $orderNewStatus = \BESTELLUNG_STATUS_IN_BEARBEITUNG;
                $comment = 'Awaiting payment';
                break;
            case Transaction::CONFIRMED:
                // The amounts are only comparable in the order currency
                $orderCurrency = $this->getOrderCurrency($order);
                if ($currency !== '' && strcasecmp($currency, $orderCurrency) !== 0) {
                    LoggerUtil::addLog(
                        'Payrexx::handleTransactionStatus(): transaction currency does not match order '
                            . $order->cBestellNr,
                        [
                            'currency' => $currency,
                            'orderCurrency' => $orderCurrency,
                        ]
                    );
                    // The merchant has to book the confirmed payment manually, once per transaction
                    if (strpos((string) $order->cKommentar, $uuid) === false) {
                        $this->updateOrderComment(
                            $order,
                            sprintf(
                                'Confirmed payment not booked, transaction currency %s does not match order '
                                    . 'currency %s (%s, %s %s)',
                                $currency,
                                $orderCurrency !== '' ? $orderCurrency : 'unknown',
                                $uuid,
                                number_format($amount / 100, 2, '.', ''),
                                $currency
                            )
                        );
                    }
                    return;
                }
                // The cart can change after its gateway was created and a bank transfer can be paid in parts,
                // so only the sum of all confirmed transactions of the gateway settles the order
                $orderTotal = $this->getOrderTotal($order);
                if ($confirmedAmount < $orderTotal) {
                    LoggerUtil::addLog(
                        'Payrexx::handleTransactionStatus(): confirmed amount does not cover order '
                            . $order->cBestellNr,
                        [
                            'confirmedAmount' => $confirmedAmount,
                            'orderTotal' => $orderTotal,
                        ]
                    );
                    return;
                }
                $this->addIncommingPayment($order, $uuid, $currency, $amount);
                return;
            case Transaction::REFUNDED:
                if (strpos($order->cKommentar, $uuid) !== false) {
                    return;
                }
                // Refunded
                $orderNewStatus = 'refunded';
                $comment = 'Payment refunded (' . $uuid . ')';
                break;
            case Transaction::PARTIALLY_REFUNDED:
                if (strpos($order->cKommentar, $uuid) !== false) {
                    return;
                }
                // partially refunded
                $orderNewStatus = 'partially-refunded';
                $comment = 'Payment was partially refunded (' . $uuid . ')';
                break;
            case Transaction::EXPIRED:
                $orderNewStatus = \BESTELLUNG_STATUS_STORNO;
                $comment = 'Payment was failed.';
                break;
            case Transaction::DECLINED:
            case Transaction::ERROR:
            case Transaction::CANCELLED:
                // The shopper can still pay the gateway after a failed attempt, so the order stays open
                return;
        }

        $allowedRefundStatuses = ['refunded', 'partially-refunded'];
        if (in_array($orderNewStatus, $allowedRefundStatuses)) {
            $this->updateOrderComment($order, $comment);
            return;
        }

        if (empty($orderNewStatus) || !$this->transitionAllowed($order->cStatus, $orderNewStatus)) {
            return;
        }
        $this->updateOrderStatus($order, $order->cStatus, $orderNewStatus, $comment);
    }

    /**
     * The shopper cancelled the payment page, so the order is cancelled unless it is paid or shipped already
     */
    public function cancelUnpaidOrder(Bestellung $order): void
    {
        if (!$this->transitionAllowed((int) $order->cStatus, \BESTELLUNG_STATUS_STORNO)) {
            return;
        }
        $this->updateOrderStatus($order, (int) $order->cStatus, \BESTELLUNG_STATUS_STORNO);
    }

    /**
     * Total in the order currency and minor units, calculated like the gateway amount
     */
    private function getOrderTotal(Bestellung $order): int
    {
        $currencyFactor = (float) $order->fWaehrungsFaktor;
        if (empty($currencyFactor)) {
            $currencyFactor = 1.0;
        }
        $paidAmount = $this->sumIncomingPayments($this->getIncomingPayments($order));
        $openAmount = (float) $order->fGesamtsumme * $currencyFactor - $paidAmount;
        $orderTotal = (int) round(round($openAmount, 2) * 100);
        return $orderTotal;
    }

    /**
     * ISO code of the order currency, also for orders that are not filled
     */
    private function getOrderCurrency(Bestellung $order): string
    {
        $currency = Shop::Container()->getDB()->select('twaehrung', 'kWaehrung', (int) $order->kWaehrung);
        return (string) ($currency->cISO ?? '');
    }

    /**
     * Payments by other providers, e.g. a JTL-Vouchers gift voucher, that reduce the amount to pay with Payrexx.
     * Payments booked by this payment method itself and payments in another currency are left out.
     */
    public function getIncomingPayments(Bestellung $order): array
    {
        if (empty($order->kBestellung)) {
            return [];
        }
        $incomingPayments = Shop::Container()->getDB()->queryPrepared(
            'SELECT `ze`.`cZahlungsanbieter`, `ze`.`fBetrag`
                FROM `tzahlungseingang` AS `ze`
                JOIN `tbestellung` AS `b` ON `b`.`kBestellung` = `ze`.`kBestellung`
                JOIN `twaehrung` AS `w` ON `w`.`kWaehrung` = `b`.`kWaehrung`
                WHERE `ze`.`kBestellung` = :orderId
                    AND `ze`.`cISO` = `w`.`cISO`
                    AND `ze`.`cZahlungsanbieter` <> `b`.`cZahlungsartName`',
            [
                ':orderId' => (int) $order->kBestellung,
            ],
            ReturnType::ARRAY_OF_OBJECTS
        );
        return $incomingPayments;
    }

    public function sumIncomingPayments(array $incomingPayments): float
    {
        $amount = array_sum(array_map(fn ($payment) => (float) $payment->fBetrag, $incomingPayments));
        return $amount;
    }

    private function transitionAllowed(int $currentStatus, int $newStatus): bool
    {
        if ($currentStatus === $newStatus) {
            return false;
        }
        // A payment status must not cancel or reopen an order that is paid or already on its way to the customer
        $completedStatuses = [
            \BESTELLUNG_STATUS_BEZAHLT,
            \BESTELLUNG_STATUS_VERSANDT,
            \BESTELLUNG_STATUS_TEILVERSANDT,
        ];
        switch ($newStatus) {
            case \BESTELLUNG_STATUS_STORNO:
                return !in_array($currentStatus, $completedStatuses);
            case \BESTELLUNG_STATUS_BEZAHLT:
                return !in_array($currentStatus, [\BESTELLUNG_STATUS_STORNO]);
            case \BESTELLUNG_STATUS_IN_BEARBEITUNG:
                return !in_array($currentStatus, $completedStatuses);
        }
        return true;
    }

    private function updateOrderStatus(
        Bestellung $order,
        int $currentStatus,
        int $newStatus,
        string $comment = ''
    ): void {
        if ($newStatus === \BESTELLUNG_STATUS_STORNO) {
            $paymentMethodEntity = new Zahlungsart((int)$order->kZahlungsart);
            $moduleId = $paymentMethodEntity->cModulId ?? '';
            $paymentMethod = new Method($moduleId);
            $paymentMethod->cancelOrder($order->kBestellung);
            return;
        }

        $oldComment = $order->cKommentar;
        if (!empty($oldComment)) {
            $oldComment = $oldComment . '; ';
        }
        Shop::Container()->getDB()->update(
            'tbestellung',
            ['kBestellung', 'cStatus'],
            [$order->kBestellung, $currentStatus],
            (object)[
                'cStatus' => $newStatus,
                'cKommentar' => $oldComment . $comment
            ]
        );
        LoggerUtil::addLog(
            sprintf(
                "Payrexx::updateOrderStatus(): status changed to the order %s from %s status to %s",
                $order->cBestellNr,
                $currentStatus,
                $newStatus
            )
        );
    }

    private function updateOrderComment(Bestellung $order, string $comment): void
    {
        $oldComment = $order->cKommentar;
        if (!empty($oldComment)) {
            $oldComment = $oldComment . '; ';
        }
        Shop::Container()->getDB()->update(
            'tbestellung',
            ['kBestellung'],
            [$order->kBestellung],
            (object)['cKommentar' =>  $oldComment . $comment]
        );
    }

    private function addIncommingPayment(
        Bestellung $order,
        string $uuid,
        string $currency,
        int $amount
    ): void {
        $paymentMethodEntity = new Zahlungsart((int)$order->kZahlungsart);
        $moduleId = $paymentMethodEntity->cModulId ?? '';

        $logData = [
            'order' => $order->cBestellNr,
            'transaction' => $uuid,
        ];

        LoggerUtil::addLog(
            'Payrexx::addIncommingPayment(): process started: ' . $order->cBestellNr,
            $logData
        );
        // The order can have further incoming payments (e.g. vouchers), so look for this transaction only
        $incommingPayment = Shop::Container()->getDB()->selectSingleRow(
            'tzahlungseingang',
            'kBestellung',
            $order->kBestellung,
            'cHinweis',
            $uuid
        );
        if (!empty($incommingPayment->kZahlungseingang)) {
            return;
        }
        $paymentMethod = new Method($moduleId);
        $paymentMethod->setOrderStatusToPaid($order);
        LoggerUtil::addLog(
            'Payrexx::addIncommingPayment(): setOrderStatusToPaid() processed: ' . $order->cBestellNr,
            $logData
        );

        $incomingPayment = new stdClass();
        $incomingPayment->fBetrag = $amount / 100;
        $incomingPayment->cISO = $currency;
        $incomingPayment->cZahlungsanbieter = $order->cZahlungsartName;
        $incomingPayment->cHinweis = $uuid;
        $paymentMethod->addIncomingPayment($order, $incomingPayment);
        LoggerUtil::addLog(
            'Payrexx::addIncommingPayment(): addIncomingPayment() processed: ' . $order->cBestellNr,
            $logData
        );
        $paymentMethod->sendConfirmationMail($order);
    }

    public function getOrderInfoByReference(string|int $referenceId): ?stdClass 
    {
        $result = Shop::Container()->getDB()->queryPrepared(
            'SELECT
                `gateway_id`,
                `order_id`
            FROM
                `plugin_jtl_payrexx_payments`
            WHERE
                (
                    `order_id` = :shopOrderId OR `order_hash` = :shopOrderId
                ) AND `order_id` IS NOT NULL',
            [
                ':shopOrderId' => $referenceId,
            ],
            ReturnType::SINGLE_OBJECT
        );
        return $result === false ? null : $result;
    }

    /**
     * The gateway referenceId is stored as order_hash, whether it is the order number or the order hash
     */
    public function isGatewayReference(string $referenceId): bool
    {
        $result = Shop::Container()->getDB()->queryPrepared(
            'SELECT `id`
                FROM `plugin_jtl_payrexx_payments`
                WHERE `order_hash` = :referenceId
                LIMIT 1',
            [':referenceId' => $referenceId],
            ReturnType::SINGLE_OBJECT
        );
        return is_object($result);
    }
}
