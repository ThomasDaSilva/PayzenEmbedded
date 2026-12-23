<?php

declare(strict_types=1);

/*************************************************************************************/
/*      This file is part of the Thelia package.                                     */
/*                                                                                   */
/*      Copyright (c) OpenStudio                                                     */
/*      email : dev@thelia.net                                                       */
/*      web : http://www.thelia.net                                                  */
/*                                                                                   */
/*      For the full copyright and license information, please view the LICENSE.txt  */
/*      file that was distributed with this source code.                             */
/*************************************************************************************/

namespace PayzenEmbedded\LyraClient;

use Lyra\Exceptions\LyraException;
use PayzenEmbedded\PayzenEmbedded;
use Thelia\Core\Translation\Translator;
use Thelia\Exception\TheliaProcessException;
use Thelia\Model\Admin;
use Thelia\Model\ModuleConfigQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderStatusQuery;

/**
 * A wrapper around the Transaction/CancelOrRefund service: gives the shopper their money back.
 */
class LyraTransactionRefundWrapper extends LyraPaymentManagementWrapper
{
    /** The module configuration key, completed with the order id, of a refund of unknown outcome. */
    public const PENDING_REFUND_KEY = 'refund_outcome_unknown_';

    /**
     * Give money back to the shopper of an order, in full or in part.
     *
     * The platform decides what the request means: a transaction waiting for its capture is
     * cancelled, a captured one gets a refund transaction of its own. A cancellation is always
     * total; lowering a transaction before its capture is the job of the update service.
     *
     * One refund at a time per order: two requests reading the same ledger would both pass its
     * check and both reach the platform.
     *
     * @param int      $amount                 in the smallest unit of the order currency
     * @param int|null $expectedRefundedAmount what the caller saw as refunded so far, in the same unit: the
     *                                         refund is refused when the platform knows another figure, so
     *                                         that a refund the caller did not see is never asked for again.
     *                                         Null skips that check, the lock and the balance alone remain.
     *
     * @throws LyraException                   when the platform cannot list the order's transactions
     * @throws TheliaProcessException          when the amount cannot be refunded, or the platform refused
     * @throws RefundOutcomeUnknownException   when the platform did not answer, or its answer could not be recorded
     * @throws OrderStatusNotUpdatedException when the money moved but the order could not follow
     */
    public function refundTransaction(Order $order, int $amount, ?string $comment = null, ?Admin $admin = null, ?int $expectedRefundedAmount = null): RefundOutcome
    {
        return $this->refundRecorded($order, $amount, $comment, $admin, $expectedRefundedAmount)->outcome;
    }

    /**
     * The same refund, with the transaction the platform created for it (or the one it
     * cancelled): what Thelia's payment journal files the refund under.
     *
     * @throws LyraException                   when the platform cannot list the order's transactions
     * @throws TheliaProcessException          when the amount cannot be refunded, or the platform refused
     * @throws RefundOutcomeUnknownException   when the platform did not answer, or its answer could not be recorded
     * @throws OrderStatusNotUpdatedException when the money moved but the order could not follow
     */
    public function refundRecorded(Order $order, int $amount, ?string $comment = null, ?Admin $admin = null, ?int $expectedRefundedAmount = null): RefundRecord
    {
        // On the contract of the sale unit the order was placed on: the platform is asked with its
        // keys, and the refund in doubt is looked up where it was written.
        return $this->forOrder($order, fn (): RefundRecord => $this->refundOnItsContract($order, $amount, $comment, $admin, $expectedRefundedAmount));
    }

    private function refundOnItsContract(Order $order, int $amount, ?string $comment, ?Admin $admin, ?int $expectedRefundedAmount): RefundRecord
    {
        if (PayzenEmbedded::getModuleId() !== (int) $order->getPaymentModuleId()) {
            throw new TheliaProcessException(
                Translator::getInstance()->trans('This order was not paid with PayZen.', [], PayzenEmbedded::DOMAIN_NAME)
            );
        }

        if ('' === (string) $order->getTransactionRef()) {
            throw new TheliaProcessException(
                Translator::getInstance()->trans('This order carries no PayZen transaction yet.', [], PayzenEmbedded::DOMAIN_NAME)
            );
        }

        $lock = $this->acquireOrderLock($order);
        try {
            // What the order stands on is read again under the lock: a notification may have moved it
            // while the operation waited. Inside the try: the lock is released whatever happens.
            $order->reload();

            // The history may be behind the platform: a refund whose answer was lost to a timeout,
            // or one made from the PayZen back-office. The platform's own list of the order's
            // transactions is recorded first, so the ledger counts what was really given back.
            // The transaction the order stands on, in another state on the platform (cancelled, or
            // captured), moves the order: that is the refresh's to do, with the order's page in sight,
            // not a side effect of a refund.
            $diverging = $this->syncTransactions($order);
            $this->refreshOrderLock($lock, $order);

            if (null !== $diverging) {
                $platform = TransactionOutcome::fromAnswer($diverging);

                // Only a payment the platform took can be given back from its back-office: a cancelled
                // one has nothing left to refund there.
                throw new TheliaProcessException(
                    Translator::getInstance()->trans(
                        $platform->isPaid()
                            ? 'PayZen holds the payment of this order as %status, which its history does not show yet: refresh the history, then try again. If the refresh cannot bring the order along, refund it from the PayZen back-office.'
                            : 'PayZen holds the payment of this order as %status, which its history does not show yet: refresh the history, then try again.',
                        ['%status' => '' !== $platform->detailedStatus ? $platform->detailedStatus : $platform->status],
                        PayzenEmbedded::DOMAIN_NAME
                    )
                );
            }

            $ledger = (new TransactionHistoryReader())->ledgerOf($order);
            $currencyCode = strtoupper($order->getCurrency()->getCode());

            // A previous refund got no answer: the platform may have made it without listing it yet.
            $pendingKey = self::PENDING_REFUND_KEY . $order->getId();
            $pending = PendingRefund::fromMarker(PayzenEmbedded::getConfigValue($pendingKey));

            if (null !== $pending) {
                if ($pending->stillUnknown($ledger->refundedAmount, time(), $ledger->maximumAmount())) {
                    throw new TheliaProcessException(
                        Translator::getInstance()->trans(
                            'A previous refund of this order got no answer from PayZen and the platform does not list it yet: check the PayZen back-office, or try again in %minutes minutes.',
                            ['%minutes' => $pending->minutesLeft(time())],
                            PayzenEmbedded::DOMAIN_NAME
                        )
                    );
                }

                // Deleted, not emptied: one row per order would be left behind for good.
                ModuleConfigQuery::create()->deleteConfigValue(PayzenEmbedded::getModuleId(), $pendingKey);
            }

            // The decision is the guard's, see RefundGuard: here it is only put into words.
            $verdict = RefundGuard::verdict($ledger, $amount, $expectedRefundedAmount);

            if (RefundVerdict::StaleView === $verdict) {
                throw new TheliaProcessException(
                    Translator::getInstance()->trans(
                        'The refunds of this order changed since the page was displayed: %refunded %currency refunded so far, %refundable %currency left to refund. Check the history before asking again.',
                        [
                            '%refunded' => RefundAmount::format($ledger->refundedAmount, $currencyCode),
                            '%refundable' => RefundAmount::format($ledger->refundableAmount(), $currencyCode),
                            '%currency' => $currencyCode,
                        ],
                        PayzenEmbedded::DOMAIN_NAME
                    )
                );
            }

            if (RefundVerdict::OutOfBounds === $verdict) {
                throw new TheliaProcessException(
                    Translator::getInstance()->trans(
                        $ledger->isCancellable()
                            ? 'This payment is waiting for its capture: it can only be cancelled in full, for %amount %currency.'
                            : 'The amount to refund should be greater than 0 and at most %amount %currency.',
                        ['%amount' => RefundAmount::format($ledger->maximumAmount(), $currencyCode), '%currency' => $currencyCode],
                        PayzenEmbedded::DOMAIN_NAME
                    )
                );
            }

            try {
                $response = $this->sendCancelOrRefundRequest($order, $amount, $comment);
            } catch (LyraException $exception) {
                // No answer is not a refusal: the platform may have processed the request before
                // the connection dropped. The next attempt starts by reading the platform's list,
                // and refuses to go on until the page shows what that list holds.
                $this->log->addError(sprintf('Order %s: PayZen did not answer the refund request: %s', $order->getRef(), $exception->getMessage()));
                $this->holdForPendingRefund($order, $ledger, $amount);

                throw new RefundOutcomeUnknownException(
                    Translator::getInstance()->trans('PayZen did not answer the refund request: refresh the order before trying again.', [], PayzenEmbedded::DOMAIN_NAME),
                    $exception
                );
            }

            try {
                return $this->processCancelOrRefundResponse($order, $response, $admin);
            } catch (UnexpectedRefundAnswerException $exception) {
                // Accepted, but in words the module cannot read: the money may have moved all the same.
                $this->log->addError(sprintf('Order %s: PayZen accepted the refund with an unexpected answer: %s', $order->getRef(), $exception->getMessage()));
                $this->holdForPendingRefund($order, $ledger, $amount);

                throw new RefundOutcomeUnknownException(
                    Translator::getInstance()->trans('PayZen accepted the refund with an answer the module cannot read: refresh the order before trying again.', [], PayzenEmbedded::DOMAIN_NAME),
                    $exception
                );
            } catch (TheliaProcessException $exception) {
                throw $exception;
            } catch (\Throwable $exception) {
                // The platform has answered: whatever failed afterwards, the money may have moved.
                $this->log->addError(sprintf('Order %s: PayZen answered the refund, but recording it failed: %s', $order->getRef(), $exception->getMessage()));
                $this->holdForPendingRefund($order, $ledger, $amount);

                throw new RefundOutcomeUnknownException(
                    Translator::getInstance()->trans('PayZen answered the refund, but its result could not be recorded: refresh the order before trying again.', [], PayzenEmbedded::DOMAIN_NAME),
                    $exception
                );
            }
        } finally {
            $this->releaseOrderLock($lock, $order);
        }
    }

    /**
     * Hold the order against another refund until the platform lists this one, see PendingRefund.
     * A marker that cannot be written leaves the outcome unknown all the same: the refusal of the
     * page that did not see the refund still stands.
     */
    private function holdForPendingRefund(Order $order, RefundLedger $ledger, int $amount): void
    {
        try {
            PayzenEmbedded::setConfigValue(self::PENDING_REFUND_KEY . $order->getId(), PendingRefund::startedAt(time(), $ledger->refundedAmount, $amount)->marker());
        } catch (\Throwable $failure) {
            $this->log->addError(sprintf('Order %s: the refund of unknown outcome could not be held: %s', $order->getRef(), $failure::class));
        }
    }

    /**
     * Build the Transaction/CancelOrRefund parameters, and call the service.
     *
     * @param int $amount in the smallest unit of the order currency
     *
     * @return array the web service result (see https://payzen.io/fr-FR/rest/V4.0/api/playground/Transaction/CancelOrRefund/)
     *
     * @throws LyraException
     */
    private function sendCancelOrRefundRequest(Order $order, int $amount, ?string $comment = null): array
    {
        $parameters = [
            'uuid' => $order->getTransactionRef(),
            'amount' => $amount,
            'currency' => strtoupper($order->getCurrency()->getCode()),
            // The platform cancels a transaction waiting for its capture, and refunds a captured one.
            'resolutionMode' => 'AUTO',
        ];

        if (null !== $comment && '' !== trim($comment)) {
            $parameters['comment'] = trim($comment);
        }

        return $this->post('V4/Transaction/CancelOrRefund', $parameters);
    }

    /**
     * Read what the platform did, record it, and move the order accordingly: cancelled when the
     * transaction was cancelled, refunded when nothing is left to refund, untouched after a
     * partial or a pending refund. An answer of another shape is refused before anything is written.
     *
     * @throws TheliaProcessException when the platform refused, or answered something unexpected
     * @throws OrderStatusNotUpdatedException when the refund is recorded but the order could not follow
     */
    private function processCancelOrRefundResponse(Order $order, array $response, ?Admin $admin = null): RefundRecord
    {
        $answer = \is_array($response['answer'] ?? null) ? $response['answer'] : [];

        // A refusal is an ERROR status with an error answer: read as the Order/Get answer is, before
        // anything in the answer is taken for a transaction.
        if (($response['status'] ?? null) !== 'SUCCESS') {
            throw new PlatformRefusalException(Translator::getInstance()->trans('Cannot refund the transaction. Error is : %message (code %code)', [
                '%code' => (string) ($answer['errorCode'] ?? 'undefined error code'),
                '%message' => (string) ($answer['errorMessage'] ?? 'undefined error message'),
            ], PayzenEmbedded::DOMAIN_NAME), isset($answer['errorCode']) ? (string) $answer['errorCode'] : null);
        }

        // The shape of this answer was taken from the documentation: keep what the platform really sends.
        $this->log->addInfo(sprintf(
            'PayZen CancelOrRefund answer for order %s: %s',
            $order->getRef(),
            // The shape only: the transaction details carry the card (masked number, expiry, 3DS data),
            // which has no place in a log. The parent and the shop marker tell whether the platform
            // names them, which is what the module relies on.
            json_encode(array_intersect_key($answer, array_flip(['uuid', 'status', 'detailedStatus', 'operationType', 'amount', 'currency', 'errorCode', 'errorMessage', 'detailedErrorCode'])) + [
                'parentTransactionUuid' => $answer['transactionDetails']['parentTransactionUuid'] ?? null,
                'shopMarker' => $answer['metadata'][TransactionOutcome::SHOP_MARKER_KEY] ?? null,
            ])
        ));

        $debitUuid = (string) $order->getTransactionRef();

        try {
            $resolution = RefundResolution::fromAnswer(
                $answer,
                $debitUuid,
                static fn (string $message, array $parameters): string => Translator::getInstance()->trans($message, $parameters, PayzenEmbedded::DOMAIN_NAME)
            );
        } catch (PlatformRefusalException $refused) {
            // The platform keeps the refused refund as a transaction and will list it: the line Thelia
            // wrote takes its uuid, or the notification and the refresh would write a second one.
            $this->tellTheJournal($order, ['operationType' => TransactionOutcome::OPERATION_CREDIT] + $answer);

            throw $refused;
        }

        $this->updateTransactionHistory($resolution->answer, $order, $admin, $debitUuid);
        // Thelia's journal learns it before the order moves. A refund: the full one then leaves the
        // journal nothing to deduce from the status. A cancellation: one that found the authorization
        // still held would release it a second time, from under this lock.
        $this->tellTheJournal($order, $resolution->answer);

        $ledgerAfter = (new TransactionHistoryReader())->ledgerOf($order);
        $outcome = $resolution->outcome($ledgerAfter);
        $currencyCode = strtoupper($order->getCurrency()->getCode());

        $this->log->addInfo(match ($outcome) {
            RefundOutcome::Cancelled => Translator::getInstance()->trans('Order %ref: transaction cancelled before its capture.', ['%ref' => $order->getRef()], PayzenEmbedded::DOMAIN_NAME),
            RefundOutcome::Refunded => Translator::getInstance()->trans('Order %ref refunded in full.', ['%ref' => $order->getRef()], PayzenEmbedded::DOMAIN_NAME),
            RefundOutcome::PartiallyRefunded => Translator::getInstance()->trans(
                'Order %ref: %amount refunded, %left left to refund.',
                [
                    '%ref' => $order->getRef(),
                    '%amount' => RefundAmount::format($resolution->transaction->amount, $currencyCode),
                    '%left' => RefundAmount::format($ledgerAfter->refundableAmount(), $currencyCode),
                ],
                PayzenEmbedded::DOMAIN_NAME
            ),
            RefundOutcome::Pending => Translator::getInstance()->trans('Order %ref: refund of %amount accepted by the platform, still running.', ['%ref' => $order->getRef(), '%amount' => RefundAmount::format($resolution->transaction->amount, $currencyCode)], PayzenEmbedded::DOMAIN_NAME),
        });

        $newStatus = match ($outcome) {
            RefundOutcome::Cancelled => OrderStatusQuery::getCancelledStatus(),
            RefundOutcome::Refunded => OrderStatusQuery::getRefundedStatus(),
            RefundOutcome::PartiallyRefunded, RefundOutcome::Pending => null,
        };

        $record = new RefundRecord($outcome, $resolution->transaction->uuid);

        if (null === $newStatus) {
            return $record;
        }

        try {
            $this->setOrderStatus($order, $newStatus);
        } catch (\Throwable $exception) {
            // The money moved and the history says so: this is not a failed refund.
            $this->log->addError(sprintf('Order %s: refund recorded, but its status could not be updated: %s', $order->getRef(), $exception->getMessage()));

            throw new OrderStatusNotUpdatedException(
                $outcome,
                Translator::getInstance()->trans('The refund was made, but the order status could not be updated: check the order.', [], PayzenEmbedded::DOMAIN_NAME),
                $exception,
                $record->transactionUuid
            );
        }

        return $record;
    }

    /**
     * Each report writes its own movement only, a credit or a debit. The platform answered whatever the
     * journal does: a journal busy past the wait learns it from the platform's notification or from a
     * refresh, and the outcome of the refund is not changed by it.
     *
     * @param array<string, mixed> $answer the transaction as the platform describes it
     */
    private function tellTheJournal(Order $order, array $answer): void
    {
        try {
            $this->reportRefund($order, $answer);
            $this->reportTransaction($order, $answer);
        } catch (\Throwable $journalFailure) {
            $this->log->addError(sprintf('Order %s: PayZen answered the refund, but the payment journal could not write it yet: %s', $order->getRef(), $journalFailure->getMessage()));
        }
    }
}
