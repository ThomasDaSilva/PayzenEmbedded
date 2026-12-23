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
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use PayzenEmbedded\Event\RefundReportedEvent;
use PayzenEmbedded\Event\TransactionReportedEvent;
use PayzenEmbedded\Model\Map\PayzenEmbeddedTransactionHistoryTableMap;
use PayzenEmbedded\Model\PayzenEmbeddedTransactionHistoryQuery;
use PayzenEmbedded\PayzenEmbedded;
use PayzenEmbedded\Service\StoredMethodRecorder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Order\Exception\OrderStatusTransitionRefusedException;
use Thelia\Exception\TheliaProcessException;
use Thelia\Log\Tlog;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CustomerPaymentMethod;
use Thelia\Model\Order;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Tools\URL;

/**
 * A wrapper around CreatePayment service to manage bith Javascript Client and PCI-DSS calls
 *
 * Created by Franck Allimant, CQFDev <franck@cqfdev.fr>
 * Date: 27/05/2019 17:33
 */

class LyraPaymentManagementWrapper extends LyraClientWrapper
{
    /** The platform answers at most this many transactions for an order (PSP_015 beyond). */
    protected const ORDER_GET_LIMIT = 30;

    /** Two platform calls of up to 45 seconds each fit in this time. */
    protected const ORDER_LOCK_TTL = 120.0;

    /** How long an operation the shop runs on its own waits for a locked order before giving up. */
    protected const ORDER_LOCK_WAIT = 15.0;

    protected ?LockFactory $lockFactory;

    protected ?StoredMethodRecorder $storedMethodRecorder;

    /**
     * @var boolean
     */
    protected $oneClickEnabled;
    /**
     * @var Tlog
     */
    protected $log;
    /**
     * @var EventDispatcherInterface
     */
    protected $dispatcher;

    /**
     * @param LockFactory|null $lockFactory the framework's lock factory. It spans every node of the
     *                                      shop only when LOCK_DSN names a network store (redis,
     *                                      pdo); the default semaphore or flock store holds one
     *                                      host. Without it, a lock on this node's file system,
     *                                      built the first time an operation asks for it: the
     *                                      notification and the payment never do.
     * @param StoredMethodRecorder|null $storedMethodRecorder keeps the card a payment registered among the
     *                                      payment methods of the customer. Without it, a card the
     *                                      platform registered is not kept, and the log says so.
     */
    public function __construct(EventDispatcherInterface $dispatcher, ?LockFactory $lockFactory = null, ?StoredMethodRecorder $storedMethodRecorder = null)
    {
        parent::__construct();

        $this->oneClickEnabled = (bool)(PayzenEmbedded::getConfigValue('allow_one_click_payments'));

        $this->log = Tlog::getInstance();
        $this->dispatcher = $dispatcher;
        $this->lockFactory = $lockFactory;
        $this->storedMethodRecorder = $storedMethodRecorder;
    }

    /**
     * One operation at a time on the money of an order: a refund and a refresh reading the same
     * ledger would both pass its checks, and a capture would cross a cancellation. One lock per
     * order and per shop, since the nodes of one host may serve several shops. The caller releases it.
     *
     * A wrapper built without the framework's factory (the notification, the payment) locks on
     * this node's file system: said in the log, since such a lock holds one server only.
     *
     * @param bool $blocking wait for the order, up to ORDER_LOCK_WAIT seconds, instead of refusing
     *                       it at once: for an operation the shop runs on its own, such as the
     *                       capture after picking, whose refusal would be read as a failed payment.
     *                       Bounded on purpose: the component's own blocking wait has no limit on
     *                       a semaphore or flock store, and a web request cannot wait that long.
     *
     * @throws TheliaProcessException when another operation holds the order, or the lock store fails
     */
    protected function acquireOrderLock(Order $order, bool $blocking = false): LockInterface
    {
        if (null === $this->lockFactory) {
            $this->log->addWarning('PayZen order lock: no lock factory given, locking on this server\'s file system only.');

            $this->lockFactory = new LockFactory(new FlockStore());
        }

        $lock = $this->lockFactory->createLock(
            'payzen-embedded-refund-' . PayzenEmbedded::shopMarker() . '-' . $order->getId(),
            self::ORDER_LOCK_TTL
        );

        $deadline = microtime(true) + ($blocking ? self::ORDER_LOCK_WAIT : 0.0);

        try {
            $acquired = $lock->acquire();

            while (!$acquired && microtime(true) < $deadline) {
                usleep(200_000);
                $acquired = $lock->acquire();
            }
        } catch (LockException $storeFailure) {
            // A store that cannot answer (redis down, no semaphore left) is not an order held by
            // someone: said as such, and read by the caller as any refusal of the module. The cause
            // stays in the log by its class only: a store's own message may quote its DSN.
            $this->log->addError(sprintf('PayZen order lock: store failure on order %d: %s caused by %s', $order->getId(), $storeFailure::class, get_debug_type($storeFailure->getPrevious())));

            throw new TheliaProcessException(
                Translator::getInstance()->trans('The order could not be locked, see the logs.', [], PayzenEmbedded::DOMAIN_NAME),
                0,
                null,
                $storeFailure
            );
        }

        if (!$acquired) {
            throw new TheliaProcessException(
                Translator::getInstance()->trans('A refund of this order is already running.', [], PayzenEmbedded::DOMAIN_NAME)
            );
        }

        // The history rows this request already read are kept in memory by the ORM and handed back
        // as they were by any later query: the rows are read again from the database under the lock.
        PayzenEmbeddedTransactionHistoryTableMap::clearInstancePool();

        return $lock;
    }

    /**
     * Keep the order held for another ORDER_LOCK_TTL between two platform calls. A store that
     * cannot extend it is refused like a store that cannot take it: nothing was sent yet.
     *
     * @throws TheliaProcessException when the store fails
     */
    protected function refreshOrderLock(LockInterface $lock, Order $order): void
    {
        try {
            $lock->refresh();
        } catch (LockException $storeFailure) {
            $this->log->addError(sprintf('PayZen order lock: refresh failed on order %d: %s', $order->getId(), $storeFailure::class));

            throw new TheliaProcessException(
                Translator::getInstance()->trans('The order could not be locked, see the logs.', [], PayzenEmbedded::DOMAIN_NAME),
                0,
                null,
                $storeFailure
            );
        }
    }

    /**
     * Give the order back once the operation is over, whatever the store says: the operation's own
     * result (money refunded, payment captured) is what the caller has to read, and a lock the store
     * cannot release expires on its own after ORDER_LOCK_TTL.
     */
    protected function releaseOrderLock(LockInterface $lock, Order $order): void
    {
        try {
            $lock->release();
        } catch (LockException $releaseFailure) {
            $this->log->addError(sprintf('PayZen order lock: release failed on order %d, it expires on its own: %s', $order->getId(), $releaseFailure::class));
        }
    }

    /**
     * Build CreatePayement web service input parameters from the givent order, and call the service.
     *
     * What is charged is what this module is to charge for the order: the balance its own part holds
     * when instant means (a gift card, a credit note) paid the rest, the total of the order otherwise.
     *
     * @param Order                      $order
     * @param CustomerPaymentMethod|null $storedMethod the card the customer chose among those kept for
     *                                                 them: it is paid with that card, and no card is
     *                                                 registered again. Without it, a new card, which the
     *                                                 customer may register.
     *
     * @return array CreatePayement response
     *
     * @throws LyraException
     * @throws \Propel\Runtime\Exception\PropelException
     */
    protected function sendCreatePayementRequest(Order $order, ?CustomerPaymentMethod $storedMethod = null)
    {
        $currency = $order->getCurrency();
        $customer = $order->getCustomer();

        // A SmartForm asked to register the card would lose its wallets, see PaymentFormAction.
        $formAction = null === $storedMethod
            ? PaymentFormAction::resolve($this->oneClickEnabled, PayzenEmbedded::isSmartFormEnabled())
            : PaymentFormAction::PAYMENT;

        // Request parameters (see https://payzen.io/en-EN/rest/V4.0/api/playground.html?ws=Charge/CreatePayment)
        $store = [
            "amount" => RefundAmount::fromMajor(PayzenEmbedded::amountToCharge($order, $this->dispatcher), $currency->getCode()),
            'contrib' => 'Thelia version ' . ConfigQuery::read('thelia_version'),
            'currency' => strtoupper($currency->getCode()),
            'orderId' => $order->getRef(),
            'formAction' => $formAction,

            'customer' => [
                'email' => $customer->getEmail(),
                'reference' => $customer->getRef()
            ],

            'strongAuthentication' => PayzenEmbedded::getConfigValue('strong_authentication', 'AUTO'),
            // Names this shop on the platform: what it lists or notifies is checked against it.
            'metadata' => [TransactionOutcome::SHOP_MARKER_KEY => PayzenEmbedded::shopMarker()],
            'ipnTargetUrl' => URL::getInstance()->absoluteUrl('/payzen-embedded/ipn-callback'),

            'transactionOptions' => [
                'cardOptions' => [
                    'captureDelay' => PayzenEmbedded::getConfigValue('capture_delay', 0),
                    'manualValidation' => PayzenEmbedded::getConfigValue('validation_mode', null) ?: null,
                    'paymentSource' => PayzenEmbedded::getConfigValue('payment_source', null) ?: null
                ]
            ],
        ];

        // Without this, the platform offers every payment method activated on the shop contract.
        if ([] !== $excludedPaymentMethods = PayzenEmbedded::getExcludedPaymentMethods()) {
            $store['excludedPaymentMethods'] = $excludedPaymentMethods;
        }

        // The card the customer chose among the ones kept for them. Never a card they did not choose:
        // a customer who wants to pay with a new card is not sent the stored one.
        if (null !== $storedMethod) {
            $store['paymentMethodToken'] = (string) $storedMethod->getToken();
        }

        return $this->post("V4/Charge/CreatePayment", $store);
    }

    /**
     * Process a CreatePayment response and update the order accordingly.
     *
     */
    public function processPaymentResponse($response)
    {
        $status = self::PAYMENT_STATUS_NOT_PAID;

        // Be sure to have transaction data.
        if (isset($response['transactions'])) {
            $orderRef = $response['orderDetails']['orderId'];

            $this->log->addInfo(Translator::getInstance()->trans("PayZen response received for order %ref.", ['%ref' => $orderRef], PayzenEmbedded::DOMAIN_NAME));

            // An order paid with another module is never moved on a PayZen notification, whatever
            // reference it names: a shop switching payment modules keeps its old references.
            if (null !== ($order = $this->getOrderByRef($orderRef)) && PayzenEmbedded::getModuleId() !== (int) $order->getPaymentModuleId()) {
                $this->log->addWarning(sprintf('PayZen notification for order %s ignored: the order was not paid with PayZen.', $orderRef));
                $order = null;
            }

            if (null !== $order) {
                // A notification may carry several transactions: the debit of each attempt, and the
                // credit of a refund. Each one is read. The platform is answered about the transaction
                // the order stands on once they are all recorded, not about the last one in the list.
                $lastStatus = self::PAYMENT_STATUS_NOT_PAID;

                // The debits first: a credit is judged against the debit the order stands on, which
                // a debit of the same notification may just have set.
                $answers = array_values(array_filter((array) $response['transactions'], '\is_array'));
                usort($answers, static fn (array $a, array $b): int => (int) TransactionOutcome::fromAnswer($a)->isCredit() <=> (int) TransactionOutcome::fromAnswer($b)->isCredit());

                foreach ($answers as $answer) {
                    $incoming = TransactionOutcome::fromAnswer($answer);

                    // The space is named once, at the top level of the notification; the marker
                    // travels on each transaction. What is not this shop's, for this order, is left
                    // out, judged on the order as the previous transaction of the list left it.
                    $provenance = new NotificationProvenance(
                        strtoupper(trim((string) ($response['orderDetails']['mode'] ?? ''))),
                        PayzenEmbedded::shopMarker(),
                        (string) $order->getTransactionRef(),
                        PayzenEmbedded::platformMode(),
                        (new TransactionHistoryReader())->uuidsOf($order)
                    );

                    if (!$provenance->accepts($incoming)) {
                        $this->log->addWarning(sprintf('PayZen notification for order %s ignored: transaction %s belongs to another shop or space, or gives money back on another transaction.', $orderRef, $incoming->uuid));
                        continue;
                    }

                    // A cancelled or lapsed transaction reaches Thelia's journal before the order is
                    // cancelled: the cancellation would otherwise find the authorization still held
                    // and ask the platform to release it again. Any other moves the order first, as
                    // the capture after picking expects.
                    if ($incoming->isUnpaid()) {
                        $this->reportTransaction($order, $answer);
                        $lastStatus = $this->processOrderStatus($order, $answer, true);
                    } else {
                        $lastStatus = $this->processOrderStatus($order, $answer, true);
                        $this->reportTransaction($order, $answer);
                    }
                }

                $governing = $this->governingTransaction($order);
                $status = null !== $governing ? $this->paymentStatusOf($governing) : $lastStatus;
            }

            $this->log->info(Translator::getInstance()->trans("PayZen payment response for order %ref processing teminated.", ['%ref' => $orderRef], PayzenEmbedded::DOMAIN_NAME));
        }

        return $status;
    }

    /**
     * Process PayZen response and update order status
     *
     * @param Order $order
     * @param $answer
     * @param bool $paymentNotification true for the notification or the answer of a payment, the only ones that
     *                                  may carry a card the shopper registered: a refresh of a transaction, an
     *                                  update or a capture never registers one
     * @return int
     * @throws \Exception
     */
    protected function processOrderStatus(Order $order, $answer, bool $paymentNotification = false)
    {
        $status = self::PAYMENT_STATUS_NOT_PAID;

        $orderStatus = $answer['status'] ?? '';
        $transactionUuid = $answer['uuid'];

        // An order can carry one transaction per payment attempt, and the platform notifies each of
        // them on its own schedule: applied in the order they arrive, the refusal of an attempt the
        // shopper gave up on would cancel an order that is paid for.
        $incoming = TransactionOutcome::fromAnswer($answer);

        // A refund is a transaction of its own that gives money back: it is recorded, and it never
        // moves the order. The refund service settles the order when the shop asks for the refund.
        if ($incoming->isCredit()) {
            $known = null;

            foreach ((new TransactionHistoryReader())->outcomesOf($order) as $row) {
                if ($row->uuid === $incoming->uuid) {
                    $known = $row;
                }
            }

            if (null !== $known && $known->isPaid() && TransactionOutcome::STATUS_UNPAID === $incoming->status) {
                $this->log->addError(sprintf('Order %s: refund transaction %s, given back, is now refused by the platform: the order status is left to the shop, check it.', $order->getRef(), $incoming->uuid));
            }

            if (!(new NotificationArbiter())->acceptsCredit($incoming, $known)) {
                $this->log->addInfo(sprintf('Order %s: refund transaction %s is already %s, the notification of it as %s is left out.', $order->getRef(), $incoming->uuid, $known?->status, $incoming->status));

                return $this->paymentStatusOf($known ?? $incoming);
            }

            $this->updateTransactionHistory($answer, $order);

            // Written to Thelia's journal before the order moves: a refund in full sets it refunded,
            // and the core, which deduces a refund from that status when its journal holds none,
            // would otherwise write a line of its own beside this one. A notification replayed
            // reports again, which the journal answers with the line it already holds.
            $this->reportRefund($order, $answer);

            $this->log->addInfo(
                Translator::getInstance()->trans(
                    "Order %ref: refund transaction %uuid (%status) recorded.",
                    ['%ref' => $order->getRef(), '%uuid' => $transactionUuid, '%status' => $orderStatus],
                    PayzenEmbedded::DOMAIN_NAME
                )
            );

            // A refund that was pending when the shop asked for it settles the order once the
            // platform confirms it and every refund of the order is confirmed too.
            $ledger = (new TransactionHistoryReader())->ledgerOf($order);

            // Only an order moved on its payment is refunded, as on a refresh.
            if ($incoming->isPaid() && '' !== (string) $order->getTransactionRef() && $ledger->isFullyRefunded()) {
                $this->setOrderStatus($order, OrderStatusQuery::getRefundedStatus());
            }

            return $this->paymentStatusOf($incoming);
        }

        $applied = GoverningTransaction::appliedBefore(
            (new TransactionHistoryReader())->outcomesOf($order),
            (string) $order->getTransactionRef(),
            $incoming
        );

        if (!(new NotificationArbiter())->accepts($incoming, $applied)) {
            $this->log->addInfo(
                Translator::getInstance()->trans(
                    "Order %ref: transaction %uuid (%status) is not the one the order stands on, the order is left as it is.",
                    ['%ref' => $order->getRef(), '%uuid' => $transactionUuid, '%status' => $orderStatus],
                    PayzenEmbedded::DOMAIN_NAME
                )
            );

            return $this->paymentStatusOf($incoming);
        }

        // The same transaction in the same state (a refresh of an authorisation still running, a
        // notification of it replayed): the history takes what changed in the details, and an order
        // that already left the unpaid state is not moved back, which would undo its preparation and
        // send the confirmation again. An order still unpaid is moved, so that the status of an
        // authorisation still running is written if the shop failed to write it the first time; a
        // finished transaction never gets this far, see NotificationArbiter.
        if ((new NotificationArbiter())->isUnchanged($incoming, $applied, (string) $order->getTransactionRef())
            && (int) $order->getStatusId() !== (int) OrderStatusQuery::getNotPaidStatus()->getId()) {
            $this->updateTransactionHistory($answer, $order);

            return $this->paymentStatusOf($incoming);
        }

        // A notification is applied in full or not at all: a history that says the transaction is
        // applied while the order did not move (a status change refused for want of stock, say)
        // would have the notification replayed left out, see undoUnappliedNotification().
        $rowBefore = $this->storedHistoryRow($order, $incoming);
        $refBefore = (string) $order->getTransactionRef();
        $versionBefore = $this->storedOrderVersion($order);

        // Update transaction history
        $this->updateTransactionHistory($answer, $order);

        $rowWritten = $this->storedHistoryRow($order, $incoming);
        // Until the reference is set, the order is as it was before the notification.
        $versionAfterRef = $versionBefore;

        try {
            $status = $this->applyTransaction($order, $incoming, $orderStatus, $transactionUuid, $versionAfterRef);
        } catch (\Throwable $failure) {
            $storedState = $failure instanceof OrderStatusTransitionRefusedException
                && \in_array($orderStatus, [TransactionOutcome::STATUS_PAID, TransactionOutcome::STATUS_RUNNING], true)
                ? $this->stateOfTheStoredOrder($order)
                : null;

            if (null !== $storedState) {
                // The platform holds money for this order and the order is cancelled (the shop did it meanwhile,
                // say), or already paid or refunded (another payment of the same order, a notification replayed at
                // the same time). Nothing transient here: a replay is refused the same way. The history row and the
                // transaction reference stay, so that the module can refund the payment (see
                // LyraTransactionRefundWrapper), and the platform is answered, so that it stops replaying. A refusal
                // of the transition graph of the shop on an order that is none of these is no such case: the order
                // is not paid, and the platform has to replay.
                $running = TransactionOutcome::STATUS_PAID !== $orderStatus;
                $this->log->addError(sprintf(
                    'Order %s: transaction %s is %s at PayZen but the order was refused that status (%s to %s): %s %s, %s.',
                    $order->getRef(),
                    $incoming->uuid,
                    $orderStatus,
                    $failure->getFromStatusCode(),
                    $failure->getToStatusCode(),
                    $running ? 'authorised' : 'paid',
                    'cancelled' === $storedState ? 'after cancellation' : 'again on an order already ' . $storedState,
                    $running ? 'to cancel at the platform' : 'to refund'
                ));

                $status = $this->paymentStatusOf($incoming);
            } else {
                try {
                    $this->undoUnappliedNotification($order, $incoming, (string) $transactionUuid, $rowBefore, $rowWritten, $refBefore, $versionAfterRef, $failure);
                } catch (\Throwable $undoFailure) {
                    // The failure to report is the one that stopped the order; the undo's own is logged.
                    $this->log->addError(sprintf('Order %s: the undo of transaction %s failed (%s).', $order->getRef(), $incoming->uuid, $undoFailure::class));
                }

                throw $failure;
            }
        }

        // The customer registered the card for 1-click payment: it joins the payment methods of the shop. Only on
        // the first notification of the transaction (no history row of it before this one): the capture of an
        // authorisation (RUNNING, then PAID) carries the same token, and a card the customer forgot in between
        // is not to come back.
        if ($paymentNotification && null === $rowBefore && isset($answer['paymentMethodToken']) && !empty($answer['paymentMethodToken'])) {
            if (null === $this->storedMethodRecorder) {
                $this->log->addWarning(sprintf('PayZen card of order %s not kept as a payment method: the wrapper was built without a recorder.', $order->getRef()));
            } else {
                try {
                    $this->storedMethodRecorder->recordFrom($order, $answer);
                } catch (\Throwable $notKept) {
                    // The order moved: the platform is answered, and a card not kept is no reason to have it
                    // replay a notification. The class only: the message of a failure may quote the token.
                    $this->log->addError(sprintf('PayZen card of order %s not kept as a payment method: %s.', $order->getRef(), $notKept::class));
                }
            }
        }

        return $status;
    }

    /**
     * The state of the order read again from the database, when the shop refusing it a status leaves nothing for the
     * platform to replay: cancelled, or already paid (paid, processing, sent) or refunded.
     *
     * @return 'cancelled'|'paid'|'refunded'|null
     */
    private function stateOfTheStoredOrder(Order $order): ?string
    {
        OrderTableMap::clearInstancePool();

        $stored = OrderQuery::create()->findPk($order->getId());

        return match (true) {
            null === $stored => null,
            $stored->isCancelled() => 'cancelled',
            $stored->isRefunded(false) => 'refunded',
            $stored->isPaid(false) => 'paid',
            default => null,
        };
    }

    /**
     * Point the order at the transaction and move it as the transaction says.
     *
     * @param-out int $versionAfterRef the version of the order once its reference is set
     *
     * @return int one of the PAYMENT_STATUS_* constants
     */
    private function applyTransaction(Order $order, TransactionOutcome $incoming, mixed $orderStatus, mixed $transactionUuid, int &$versionAfterRef): int
    {
        $status = self::PAYMENT_STATUS_NOT_PAID;
        // Authorizing first, an authorization not captured yet leaves the order to Thelia's payment
        // journal, which holds it for its capture; see OrderMove. Read on the order and the
        // transaction, not on the configuration, which may have changed since the payment.
        $move = OrderMove::for($incoming, PayzenEmbedded::authorizesFirstFor($order, $incoming));

        // Store the transaction ID
        $event = new OrderEvent($order);
        $event
            ->setTransactionRef($transactionUuid)
            ->setSourceModuleCode(PayzenEmbedded::getModuleCode());
        $this->dispatcher->dispatch($event, TheliaEvents::ORDER_UPDATE_TRANSACTION_REF);

        // Every save of the order from here on is a move, whatever status it ends on: a host module
        // may bring it back to the status it had (the capture after picking sets it paid, then back
        // to its own status), and a failure after that is no failure to move it.
        // Read in memory, not in the database: another notification may save the order meanwhile,
        // and its save would be taken for this one's. The object is the one the reference was saved on.
        $versionAfterRef = max((int) $order->getVersion(), $versionAfterRef);

        if ($orderStatus === 'PAID') {
            $this->log->addInfo(Translator::getInstance()->trans("Order %ref payment was successful.", ['%ref' => $order->getRef()], PayzenEmbedded::DOMAIN_NAME));

            // Payment OK ! Unless every cent of it was already given back: a refund notified or
            // listed before its payment settles the order as soon as the order stands on that payment.
            if (OrderMove::Paid === $move) {
                $this->setOrderStatus(
                    $order,
                    (new TransactionHistoryReader())->ledgerOf($order)->isFullyRefunded()
                        ? OrderStatusQuery::getRefundedStatus()
                        : OrderStatusQuery::getPaidStatus()
                );
            }

            $status = self::PAYMENT_STATUS_PAID;
        } else if ($orderStatus === 'UNPAID') {
            $this->log->addInfo(Translator::getInstance()->trans("Order %ref payment was not successful.", ['%ref' => $order->getRef()], PayzenEmbedded::DOMAIN_NAME));

            // Cancel the order
            $this->setOrderStatus($order, OrderStatusQuery::getCancelledStatus());
        } else if ($orderStatus === 'RUNNING') {
            $this->log->addInfo(Translator::getInstance()->trans("Order %ref payment is in progress (%status).", ['%status' => $orderStatus, '%ref' => $order->getRef()], PayzenEmbedded::DOMAIN_NAME));

            // Consider order as paid, unless it waits for its capture.
            if (OrderMove::Paid === $move) {
                $this->setOrderStatus($order, OrderStatusQuery::getPaidStatus());
            }

            $status = self::PAYMENT_STATUS_IN_PROGRESS;
        } else {
            // This payment is not supported.
            $this->log->addInfo(Translator::getInstance()->trans("Order %ref payment is unsupported (%status).", ['%status' => $orderStatus, '%ref' => $order->getRef()], PayzenEmbedded::DOMAIN_NAME));

            $status = self::PAYMENT_STATUS_ERROR;
        }

        return $status;
    }

    /**
     * Lets Thelia's payment journal learn a refund the platform made or refused, once the history
     * holds it; see EventListener\RefundJournalListener. Any other transaction is none of its business.
     *
     * @param array<string, mixed> $answer the transaction as the platform describes it
     */
    protected function reportRefund(Order $order, array $answer): void
    {
        if (!TransactionOutcome::fromAnswer($answer)->isCredit()) {
            return;
        }

        $this->dispatcher->dispatch(new RefundReportedEvent($order, $answer), PayzenEmbedded::REFUND_REPORTED_EVENT);
    }

    /**
     * Runs $work with the lock of the order held, waited for, and the order read again under it.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function withOrderLock(Order $order, callable $work): mixed
    {
        $lock = $this->acquireOrderLock($order, true);

        try {
            $order->reload();

            return $work();
        } finally {
            $this->releaseOrderLock($lock, $order);
        }
    }

    /**
     * Lets Thelia's payment journal learn what the platform reported, once the history holds it and
     * the order moved on it; see EventListener\PaymentJournalListener.
     */
    protected function reportTransaction(Order $order, array $answer): void
    {
        $this->dispatcher->dispatch(new TransactionReportedEvent($order, $answer), PayzenEmbedded::TRANSACTION_REPORTED_EVENT);
    }

    /**
     * Put the history and the order reference back as they were when the order did not move: the
     * notification replayed, or the history refresh, then applies the transaction again instead of
     * finding it applied. The order is read under a row lock, and nothing is undone when it was saved
     * since the reference was set (it moved, whatever status it ends on), when it stands on another
     * transaction, or when the history row is no longer the one this notification wrote (another
     * notification, or a refresh, wrote it meanwhile): what they wrote stands.
     *
     * @param array<string, mixed>|null $rowBefore  the history row of the transaction before the notification, null if there was none
     * @param array<string, mixed>|null $rowWritten the row as the notification wrote it
     */
    private function undoUnappliedNotification(
        Order $order,
        TransactionOutcome $incoming,
        string $transactionRef,
        ?array $rowBefore,
        ?array $rowWritten,
        string $refBefore,
        int $versionUnmoved,
        \Throwable $failure,
    ): void {
        $connection = null;
        $undone = false;

        try {
            $connection = Propel::getWriteConnection(OrderTableMap::DATABASE_NAME);
            $connection->beginTransaction();

            // select() of several columns hands back an array of them, not an order.
            /** @var array<string, mixed>|null $stored */
            $stored = OrderQuery::create()
                ->filterById($order->getId())
                ->select(['Version', 'TransactionRef'])
                ->lockForUpdate()
                ->findOne($connection);

            if (!\is_array($stored) || (int) $stored['Version'] !== $versionUnmoved || (string) $stored['TransactionRef'] !== $transactionRef) {
                $connection->commit();

                return;
            }

            PayzenEmbeddedTransactionHistoryTableMap::clearInstancePool();
            $row = null === $rowWritten ? null : PayzenEmbeddedTransactionHistoryQuery::create()
                ->filterByOrderId($order->getId())
                ->filterByUuid(mb_substr((string) $incoming->uuid, 0, 128))
                ->filterByStatus($rowWritten['Status'])
                ->filterByDetailedstatus($rowWritten['Detailedstatus'], null === $rowWritten['Detailedstatus'] ? Criteria::ISNULL : Criteria::EQUAL)
                ->filterByAmount($rowWritten['Amount'], null === $rowWritten['Amount'] ? Criteria::ISNULL : Criteria::EQUAL)
                ->filterByUpdatedAt($rowWritten['UpdatedAt'])
                ->lockForUpdate()
                ->findOne($connection);

            if (null !== $row && null === $rowBefore) {
                $row->delete($connection);
            } elseif (null !== $row) {
                $row->fromArray($rowBefore);
                $row->keepUpdateDateUnchanged()->save($connection);
            }

            if ($transactionRef !== $refBefore) {
                OrderQuery::create()->filterById($order->getId())->update(['TransactionRef' => '' === $refBefore ? null : $refBefore], $connection);
            }

            $connection->commit();
            $undone = true;
        } catch (\Throwable $undoFailure) {
            $this->log->addError(sprintf(
                'Order %s: transaction %s could not be applied (%s) nor its record undone (%s): check the order against the PayZen back-office.',
                $order->getRef(),
                $incoming->uuid,
                $failure::class,
                $undoFailure::class
            ));

            try {
                $connection?->rollBack();
            } catch (\Throwable) {
                // The connection is gone: the database drops what it did not commit.
            }
        }

        if (!$undone) {
            return;
        }

        // Committed: what follows can no longer make the undo a failure.
        $this->log->addError(sprintf(
            'Order %s: transaction %s (%s) could not be applied (%s), its record is undone so that a replayed notification or a history refresh applies it again.',
            $order->getRef(),
            $incoming->uuid,
            $incoming->status,
            $failure::class
        ));

        try {
            // What the failed move left in memory is not the order.
            $order->reload();
        } catch (\Throwable) {
            // The caller rethrows the failure and leaves this order: the database holds the undo.
        }
    }

    /**
     * The history row of a transaction as the database holds it, not as the ORM remembers it.
     *
     * @return array<string, mixed>|null
     */
    protected function storedHistoryRow(Order $order, TransactionOutcome $transaction): ?array
    {
        PayzenEmbeddedTransactionHistoryTableMap::clearInstancePool();

        return PayzenEmbeddedTransactionHistoryQuery::create()
            ->filterByOrderId($order->getId())
            ->filterByUuid(mb_substr((string) $transaction->uuid, 0, 128))
            ->findOne()
            ?->toArray();
    }

    /** The version of the order as the database holds it: every save of the order adds one. */
    private function storedOrderVersion(Order $order): int
    {
        return (int) OrderQuery::create()->filterById($order->getId())->select('Version')->findOne();
    }

    /**
     * Record every transaction the platform holds for the order, credits included, through the
     * Order/Get service. Nothing here moves the order: the history catches up, whatever the
     * notification arbiter would say, since the platform's list is the truth about its own
     * transactions. The one transaction left out is the one the order stands on when the platform
     * holds it in another state than the history: only the notification path (the notification, or
     * the Transaction/Get of the refresh) writes it, and moves the order with it. A transaction the
     * platform lists under this reference for another shop, another space or another order is left
     * out too, see TransactionProvenance.
     *
     * @param list<array<string, mixed>> $credits filled with the refunds listed, as the platform answered them
     *
     * @return array<string, mixed>|null the transaction the order stands on, as the platform answered
     *                                   it, when that is not the state the history holds (nor wrote)
     *
     * @throws LyraException
     * @throws TheliaProcessException when the platform cannot list the order's transactions
     */
    protected function syncTransactions(Order $order, array &$credits = []): ?array
    {
        $credits = [];
        $response = $this->post('V4/Order/Get', ['orderId' => $order->getRef()]);

        $transactions = $response['answer']['transactions'] ?? null;

        if (($response['status'] ?? null) !== 'SUCCESS' || !\is_array($transactions)) {
            throw new TheliaProcessException(
                Translator::getInstance()->trans(
                    'Cannot list the transactions of the order with PayZen. Error is : %message (code %code)',
                    [
                        '%code' => (string) ($response['answer']['errorCode'] ?? 'undefined error code'),
                        '%message' => (string) ($response['answer']['errorMessage'] ?? 'undefined error message'),
                    ],
                    PayzenEmbedded::DOMAIN_NAME
                )
            );
        }

        if (\count($transactions) >= self::ORDER_GET_LIMIT) {
            $this->log->addWarning(sprintf(
                'PayZen Order/Get answered %d transactions for order %s, its limit: the list may be incomplete.',
                \count($transactions),
                $order->getRef()
            ));
        }

        $provenance = new TransactionProvenance(
            (string) $order->getRef(),
            PayzenEmbedded::platformMode(),
            PayzenEmbedded::shopMarker(),
            (string) $order->getTransactionRef(),
            (new TransactionHistoryReader())->uuidsOf($order)
        );

        $governingRef = (string) $order->getTransactionRef();
        $governingKnown = null;
        $diverging = null;

        foreach ((new TransactionHistoryReader())->outcomesOf($order) as $row) {
            if ('' !== $governingRef && $row->uuid === $governingRef) {
                $governingKnown = $row;
            }
        }

        foreach ($transactions as $answer) {
            if (!\is_array($answer) || !\is_string($answer['uuid'] ?? null) || 1 !== preg_match('/^[0-9a-f]{32}$/i', $answer['uuid'])) {
                continue;
            }

            // Order/Get lists every attempt of the order: no debit hint here, a transaction that
            // does not say its operation type is a debit like any attempt.
            $outcome = TransactionOutcome::fromAnswer($answer);

            if (!$provenance->accepts($outcome)) {
                $this->log->addWarning(sprintf(
                    'PayZen transaction %s listed for order %s is not this shop\'s, for this order: ignored (%s).',
                    $outcome->uuid,
                    $order->getRef(),
                    json_encode(['orderId' => $outcome->orderRef, 'mode' => $outcome->mode, 'marked' => null !== $outcome->shopMarker, 'parent' => $outcome->parentUuid])
                ));

                continue;
            }

            // The transaction the order stands on, in a state the history does not hold (the platform
            // cancelled it, or captured it), is left to the notification path that moves the order:
            // written here, it would be taken for applied, and the order would never follow. Its
            // details (a capture date, a detailed status) are written, the status is the same.
            if (GoverningTransaction::divergesFrom($governingKnown, $outcome, $governingRef)) {
                $diverging = $answer;

                continue;
            }

            $this->updateTransactionHistory($answer, $order);

            if ($outcome->isCredit()) {
                $credits[] = $answer;
            }
        }

        return $diverging;
    }

    /**
     * What the platform says about a transaction, in the terms the caller answers the platform in.
     * Used when the shop declines to move the order on this transaction: the acknowledgement still
     * has to report the transaction the platform asked about.
     */
    protected function paymentStatusOf(TransactionOutcome $outcome): int
    {
        return match ($outcome->status) {
            TransactionOutcome::STATUS_PAID => self::PAYMENT_STATUS_PAID,
            TransactionOutcome::STATUS_UNPAID => self::PAYMENT_STATUS_NOT_PAID,
            TransactionOutcome::STATUS_RUNNING => self::PAYMENT_STATUS_IN_PROGRESS,
            default => self::PAYMENT_STATUS_ERROR,
        };
    }

    /**
     * Get an order and issue a log message if not found.
     * @param string $orderReference
     * @return null|\Thelia\Model\Order
     */
    protected function getOrderByRef($orderReference)
    {
        if (null !== $orderReference) {
            if (null === $order = OrderQuery::create()->filterByRef($orderReference)->findOne()) {
                $this->log->addError(
                    Translator::getInstance()->trans("Unknown order reference:  %ref", array('%ref' => $orderReference))
                );
            }

            return $order;
        }

        return null;
    }

    /**
     * Get an order by transaction ID and issue a log message if not found.
     *
     * @param string $transactionRef
     * @return null|\Thelia\Model\Order
     */
    protected function getOrderByTransaction($transactionRef)
    {
        if (null !== $transactionRef) {
            if (null === $order = OrderQuery::create()->filterByTransactionRef($transactionRef)->findOne()) {
                $this->log->addError(
                    Translator::getInstance()->trans("Unknown order for transaction:  %ref", array('%ref' => $transactionRef))
                );
            }

            return $order;
        }

        return null;
    }

    /**
     * Update an order status
     *
     * @param Order $order
     * @param OrderStatus $orderStatus
     */
    protected function setOrderStatus(Order $order, OrderStatus $orderStatus)
    {
        // Prevent sending several confirmation emails
        if ($order->getStatusId() !== $orderStatus->getId()) {
            // The module names itself as the source: an order paid with several means settles the
            // part this module holds on its confirmation, and a confirmation of an order the shop
            // cancelled since (the card was given back) is only kept, to be refunded, when the
            // provider of the order's part is the one that confirms.
            $event = (new OrderEvent($order))
                ->setStatus($orderStatus->getId())
                ->setSourceModuleCode(PayzenEmbedded::getModuleCode());

            $this->dispatcher->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);
        }
    }
}
