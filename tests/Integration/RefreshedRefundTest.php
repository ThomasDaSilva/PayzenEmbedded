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

namespace PayzenEmbedded\Tests\Integration;

use Lyra\Exceptions\LyraException;
use PayzenEmbedded\PayzenEmbedded;
use Symfony\Component\Lock\LockFactory;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\Enum\RefundReason;
use Thelia\Domain\Payment\Exception\PaymentJournalBusyException;
use Thelia\Domain\Payment\Exception\PaymentProviderUnreachableException;
use Thelia\Domain\Payment\Exception\PaymentRefusedException;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Domain\Payment\Service\PaymentTransactionTotalsReader;
use Thelia\Model\Order;

/**
 * A refund whose notification never came, or came too early, is learnt by the history refresh: the
 * journal holds it, once, before the order is set refunded.
 */
final class RefreshedRefundTest extends RefundIntegrationTestCase
{
    private const CREDIT = 'dddd0000000000000000000000000001';

    public function testAnOrderCapturedThenRefundedAtPayZenGetsItsRefundLineOnARefresh(): void
    {
        $this->setModuleConfig('validation_mode', 'YES');
        [$order, $debit] = $this->authorizedOrder();
        $this->capture($order, $debit, 40.0, 4000);
        $this->platform->listed[] = $this->credit($order, $debit, self::CREDIT, 4000);

        $this->refresh($order);
        $this->assertRefundedOnce($order, '40.000000');

        $this->refresh($order);
        $this->assertRefundedOnce($order, '40.000000');
        self::assertCount(1, $this->journal($order, PaymentTransactionType::CAPTURE));
        self::assertCount(1, $this->journal($order, PaymentTransactionType::VOID));
    }

    public function testAPaymentTakenAtOnceGetsOneRefundAndNoneDeducedFromTheStatus(): void
    {
        [$order, $debit] = $this->paidOrder();
        $this->platform->listed[] = $this->credit($order, $debit, self::CREDIT, 10000);

        $this->refresh($order);
        $this->refresh($order);

        $this->assertRefundedOnce($order, '100.000000');
    }

    public function testARefundNotifiedBeforeItsCaptureIsWrittenByTheRefresh(): void
    {
        $this->setModuleConfig('validation_mode', 'YES');
        [$order, $debit] = $this->authorizedOrder();
        $credit = $this->credit($order, $debit, self::CREDIT, 10000);
        $this->wrapper()->processPaymentResponse($this->notificationOf($order, $credit));
        self::assertSame([], $this->journal($order, PaymentTransactionType::REFUND), 'Nothing captured yet: the journal refused it.');

        $orderDetails = ['orderId' => $order->getRef(), 'mode' => PayzenEmbedded::platformMode()];
        $this->platform->listed = [
            $this->notificationOfAPaymentOf($order, 10000, ['uuid' => $debit, 'detailedStatus' => 'CAPTURED'])['transactions'][0] + ['orderDetails' => $orderDetails],
            $credit,
        ];
        $this->refresh($order);

        self::assertCount(1, $this->journal($order, PaymentTransactionType::CAPTURE));
        $this->assertRefundedOnce($order, '100.000000');
    }

    public function testARefundTheliaAskedWithoutAnAnswerIsSettledByTheRefresh(): void
    {
        [$order, $debit] = $this->paidOrder();
        $this->platform->refundAnswer = new LyraException('Connection reset');

        try {
            $this->getService(PaymentRefundService::class)->refund($order, 30.0, RefundReason::Other);
            self::fail('The outcome is unknown.');
        } catch (PaymentProviderUnreachableException) {
        }

        $asked = $this->journal($order, PaymentTransactionType::REFUND)[0];
        $this->platform->listed[] = $this->credit($order, $debit, self::CREDIT, 3000);

        $this->refresh($order);

        $refunds = $this->journal($order, PaymentTransactionType::REFUND);
        self::assertCount(1, $refunds);
        self::assertSame($asked->getId(), $refunds[0]->getId());
        self::assertTrue($refunds[0]->isSucceeded());
        self::assertSame(self::CREDIT, $refunds[0]->getPspReference());
        self::assertTrue($this->reread($order)->isPaid(false));
    }

    public function testARefundRefusedToTheliaIsNotWrittenAgainByTheRefresh(): void
    {
        [$order, $debit] = $this->paidOrder();
        // The recording client lists the refused credit from then on, as PayZen does.
        $this->platform->refundAnswer = ['status' => 'SUCCESS', 'answer' => $this->credit($order, $debit, self::CREDIT, 3000, 'UNPAID', ['errorCode' => 'PSP_097', 'errorMessage' => 'Refused by the bank'])];

        try {
            $this->getService(PaymentRefundService::class)->refund($order, 30.0, RefundReason::Other);
            self::fail('The refusal must reach the dialog.');
        } catch (PaymentRefusedException) {
        }

        $this->refresh($order);

        $refunds = $this->journal($order, PaymentTransactionType::REFUND);
        self::assertCount(1, $refunds);
        self::assertSame(PaymentTransactionState::FAILED->value, $refunds[0]->getState());
        self::assertSame(self::CREDIT, $refunds[0]->getPspReference());
    }

    public function testARefundRefusedAtPayZenIsWrittenAsFailedByTheRefresh(): void
    {
        [$order, $debit] = $this->paidOrder();
        $this->platform->listed[] = $this->credit($order, $debit, self::CREDIT, 2000, 'UNPAID', ['errorCode' => 'PSP_098']);

        $this->refresh($order);
        $this->refresh($order);

        $refunds = $this->journal($order, PaymentTransactionType::REFUND);
        self::assertCount(1, $refunds);
        self::assertSame(PaymentTransactionState::FAILED->value, $refunds[0]->getState());
        self::assertSame('PSP_098', $refunds[0]->getErrorCode());
        self::assertTrue($this->reread($order)->isPaid(false));
    }

    public function testAJournalBusyDuringTheRefreshLeavesTheOrderAsItIsUntilTheNextOne(): void
    {
        [$order, $debit] = $this->paidOrder();
        $this->platform->listed[] = $this->credit($order, $debit, self::CREDIT, 10000);
        $busy = static function (): never {
            throw new PaymentJournalBusyException('Another worker holds the journal.');
        };
        $this->dispatcher()->addListener(PayzenEmbedded::REFUND_REPORTED_EVENT, $busy, 255);

        try {
            $this->refresh($order);
            self::fail('The administrator must know the refresh did not go through.');
        } catch (PaymentJournalBusyException) {
        } finally {
            $this->dispatcher()->removeListener(PayzenEmbedded::REFUND_REPORTED_EVENT, $busy);
        }

        self::assertTrue($this->reread($order)->isPaid(false), 'Not refunded without its line.');
        self::assertSame([], $this->journal($order, PaymentTransactionType::REFUND));

        $this->refresh($order);
        $this->assertRefundedOnce($order, '100.000000');
    }

    private function refresh(Order $order): void
    {
        $client = new RecordingGetClient($this->dispatcher(), $this->getService(LockFactory::class), null);
        $client->listed = $this->platform->listed;
        $client->getTransaction($this->reread($order));
    }

    private function assertRefundedOnce(Order $order, string $amount): void
    {
        $refunds = $this->journal($order, PaymentTransactionType::REFUND);
        self::assertCount(1, $refunds);
        self::assertTrue($refunds[0]->isSucceeded());
        self::assertSame($amount, $refunds[0]->getAmount());
        self::assertSame(self::CREDIT, $refunds[0]->getPspReference(), 'The refund PayZen made, not one deduced from the status.');
        self::assertNull($refunds[0]->getErrorCode());
        self::assertSame('0.000000', $this->getService(PaymentTransactionTotalsReader::class)->forOrder((int) $order->getId())->refundable());
        self::assertTrue($this->reread($order)->isRefunded());
    }
}
