<?php
/*************************************************************************************/
/*      Copyright (c) Franck Allimant, CQFDev                                        */
/*      email : thelia@cqfdev.fr                                                     */
/*      web : http://www.cqfdev.fr                                                   */
/*                                                                                   */
/*      For the full copyright and license information, please view the LICENSE      */
/*      file that was distributed with this source code.                             */
/*************************************************************************************/

namespace PayzenEmbedded\LyraClient;

use Lyra\Exceptions\LyraException;
use PayzenEmbedded\PayzenEmbedded;
use Thelia\Core\Translation\Translator;
use Thelia\Exception\TheliaProcessException;
use Thelia\Model\Order;
use Thelia\Model\OrderStatusQuery;

/**
 * A wrapper around CreatePayment service to manage bith Javascript Client and PCI-DSS calls
 *
 * Created by Franck Allimant, CQFDev <franck@cqfdev.fr>
 * Date: 27/05/2019 17:33
 */

class LyraTransactionGetWrapper extends LyraPaymentManagementWrapper
{
    /**
     * Bring the order up to date with the platform: every transaction the platform lists for the
     * order (a refund made from the PayZen back-office, a cancellation, an attempt the notification
     * never reached the shop for) is recorded first, as the platform holds it, which the arbiter
     * alone would refuse once the transaction is finished. Then the transaction the order stands on
     * is read and may move the order, as a notification would, with the refunds already counted: a
     * refund that leaves nothing to refund settles the order. A cancellation made from the PayZen
     * back-office cancels the order while the history holds the authorisation as running; one of a
     * payment the history already holds as paid only shows in the history, and leaves the order
     * status to the shop.
     *
     * An order without a transaction yet (its notification never came) has only the platform's
     * list to learn from. The order is held while it is read, so that a refund and a refresh
     * never write its history at the same time.
     *
     * @return list<TransactionOutcome> the attempts the platform lists that outrank the one the order
     *                                   stands on: only their notification moves the order onto them
     *
     * @throws LyraException
     * @throws TheliaProcessException when the order was not paid with PayZen, is held by another
     *                                operation, or the platform refused
     */
    public function getTransaction(Order $order): array
    {
        // On the contract of the sale unit the order was placed on.
        return $this->forOrder($order, fn (): array => $this->refreshOrder($order));
    }

    /**
     * @return list<TransactionOutcome>
     */
    private function refreshOrder(Order $order): array
    {
        if (PayzenEmbedded::getModuleId() !== (int) $order->getPaymentModuleId()) {
            throw new TheliaProcessException(
                Translator::getInstance()->trans('This order was not paid with PayZen.', [], PayzenEmbedded::DOMAIN_NAME)
            );
        }

        $lock = $this->acquireOrderLock($order);
        try {
            // What the order stands on is read again under the lock: a notification may have moved it
            // while the operation waited. Inside the try: the lock is released whatever happens.
            $order->reload();

            // The platform's list first: the refunds it holds are in the history before the transaction
            // the order stands on moves it, so that an order refunded on the platform goes to refunded,
            // not through paid (and the host's pickup notice). The list leaves that transaction to the
            // notification path when it changed, see syncTransactions().
            $credits = [];
            $diverging = $this->syncTransactions($order, $credits);
            $heldBack = null === $diverging ? null : TransactionOutcome::fromAnswer($diverging);
            $rowAtList = null === $heldBack ? null : $this->storedHistoryRow($order, $heldBack);
            $this->refreshOrderLock($lock, $order);

            if ('' !== (string) $order->getTransactionRef()) {
                $this->processTransactionGetResponse($this->sendTransactionGetRequest($order));
                // What the response did to the order is read back from the database.
                $order->reload();
            }

            // Once the order had its chance to move on it, the transaction the list held back is
            // written as the platform listed it, where the arbiter left it (a finished one), unless
            // something wrote it since the list was read: that answer is the later one.
            if (null !== $heldBack && $this->storedHistoryRow($order, $heldBack) === $rowAtList) {
                $this->updateTransactionHistory($diverging, $order);
            }

            $ledger = (new TransactionHistoryReader())->ledgerOf($order);

            // Only an order moved on its payment is refunded: one that carries no transaction yet was
            // never paid in the shop's eyes, and the notification of its payment would undo the status.
            if ('' !== (string) $order->getTransactionRef()) {
                // Thelia's journal learns the refunds the platform lists once it holds the capture they
                // give back, and before the order is set refunded: a journal that is busy stops the
                // refresh here, and the next one starts again.
                $this->reportListedRefunds($order, $credits);
                // The journal moves the order once everything taken was given back.
                $order->reload();

                if ($ledger->isFullyRefunded()) {
                    $this->setOrderStatus($order, OrderStatusQuery::getRefundedStatus());
                }
            }

            return GoverningTransaction::outrankingAttempts(
                (new TransactionHistoryReader())->outcomesOf($order),
                (string) $order->getTransactionRef()
            );
        } finally {
            $this->releaseOrderLock($lock, $order);
        }
    }

    /**
     * Only the refunds of the payment the order stands on: those of another payment of the order give
     * back nothing the journal holds. The refunds made come first: one asked from Thelia and left
     * without an answer is found by its amount, and a refusal of the same amount is not its outcome.
     *
     * @param list<array<string, mixed>> $credits the refunds as the platform listed them
     */
    private function reportListedRefunds(Order $order, array $credits): void
    {
        $refused = [];

        foreach ($credits as $credit) {
            $outcome = TransactionOutcome::fromAnswer($credit);

            if (null !== $outcome->parentUuid && $outcome->parentUuid !== (string) $order->getTransactionRef()) {
                continue;
            }

            if ($outcome->isUnpaid()) {
                $refused[] = $credit;

                continue;
            }

            $this->reportRefund($order, $credit);
        }

        foreach ($refused as $credit) {
            $this->reportRefund($order, $credit);
        }
    }

    /**
     * Build the Transaction/Update parameters, and call te service.
     *
     * @param Order $order the order to process
     *
     * @return array the web service result Common/ResponseCodeAnswer (see https://payzen.io/fr-FR/rest/V4.0/api/playground.html?ws=Common/ResponseCodeAnswer)
     *
     * @throws LyraException
     */
    public function sendTransactionGetRequest(Order $order)
    {
        // Request parameters (see https://payzen.io/fr-FR/rest/V4.0/api/playground.html?ws=Transaction/Update)
        $parameters = [
            'uuid' => $order->getTransactionRef()
        ];

        return $this->post("V4/Transaction/Get", $parameters);
    }

    /**
     * Process a Transaction/Update response and update the order accordingly.
     *
     * @param array $response a CreatePayment response
     * @return int the payment status, one of self::PAYMENT_STATUS_* value
     * @throws \Exception
     */
    public function processTransactionGetResponse($response)
    {
        $paymentStatus = self::PAYMENT_STATUS_NOT_PAID;

        // Be sure to have transaction data: an ERROR status carries an error answer, never a transaction.
        if (($response['status'] ?? null) === 'SUCCESS' && isset($response['answer']['uuid'])) {
            $orderTransaction = $response['answer']['uuid'];

            if (null !== $order = $this->getOrderByTransaction($orderTransaction)) {
                // As for a notification: a cancelled or lapsed transaction reaches Thelia's journal before
                // the order is cancelled, which would otherwise ask the platform to release it again.
                if (TransactionOutcome::fromAnswer($response['answer'])->isUnpaid()) {
                    $this->reportTransaction($order, $response['answer']);
                    $paymentStatus = $this->processOrderStatus($order, $response['answer']);
                } else {
                    $paymentStatus = $this->processOrderStatus($order, $response['answer']);
                    $this->reportTransaction($order, $response['answer']);
                }
            }
        } else {
            throw new TheliaProcessException(
                Translator::getInstance()->trans(
                    'Cannnot get transaction information %code : %message',
                    [
                        '%code' => isset($response['answer']['errorCode']) ? $response['answer']['errorCode'] : 'undefined error code',
                        '%message' => isset($response['answer']['errorMessage']) ? $response['answer']['errorMessage'] : 'undefined error message',
                    ],
                    PayzenEmbedded::DOMAIN_NAME
                )
            );
        }

        return $paymentStatus;
    }
}
