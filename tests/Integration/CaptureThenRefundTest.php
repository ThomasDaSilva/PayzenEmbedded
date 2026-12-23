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

use PayzenEmbedded\PayzenEmbedded;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\Enum\RefundReason;
use Thelia\Domain\Payment\Exception\InvalidPaymentAmountException;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Domain\Payment\Service\PaymentTransactionTotalsReader;
use Thelia\Model\Order;

/**
 * Authorizing first, then refunding: only what the capture took is given back, what the capture let go
 * stays a release, and neither movement is ever written as the other.
 */
final class CaptureThenRefundTest extends RefundIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->setModuleConfig('validation_mode', 'YES');
    }

    public function testAnAuthorizationHasNothingToRefund(): void
    {
        [$order] = $this->authorizedOrder();

        try {
            $this->getService(PaymentRefundService::class)->refund($order, 100.0, RefundReason::Other);
            self::fail('Nothing was taken: nothing is given back.');
        } catch (InvalidPaymentAmountException) {
        }

        self::assertSame([], $this->platform->sent, 'PayZen was not asked.');
        self::assertSame([], $this->journal($order, PaymentTransactionType::REFUND));
        self::assertSame([], $this->journal($order, PaymentTransactionType::VOID));
    }

    public function testAfterAPartialCaptureOnlyWhatWasTakenIsRefunded(): void
    {
        [$order, $debit] = $this->authorizedOrder();
        $captured = $this->capture($order, $debit, 40.0, 4000);
        $order = $this->reread($order);

        self::assertTrue($order->isPaid(false));
        self::assertSame('40.000000', $this->refundable($order), 'The 60.00 let go were never taken.');
        self::assertFalse((new PayzenEmbedded())->refundsOnlyInFull($order));

        try {
            $this->getService(PaymentRefundService::class)->refund($order, 50.0, RefundReason::Other);
            self::fail('More than what was captured cannot be given back.');
        } catch (InvalidPaymentAmountException) {
        }

        self::assertSame([], $this->platform->refundRequests(), 'PayZen was not asked for more than it took.');

        $credit = $this->credit($order, $debit, 'cccc0000000000000000000000000001', 4000);
        $this->platform->refundAnswer = ['status' => 'SUCCESS', 'answer' => $credit];
        $this->getService(PaymentRefundService::class)->refund($order, 40.0, RefundReason::Returned);

        $this->assertCapturedReleasedAndRefundedOnce($order, 'cccc0000000000000000000000000001');
        self::assertTrue($this->reread($order)->isRefunded());

        // Both notifications come again: each finds its own lines.
        $this->wrapper()->processPaymentResponse($this->notificationOf($order, $credit));
        $this->wrapper()->processPaymentResponse($captured);

        $this->assertCapturedReleasedAndRefundedOnce($order, 'cccc0000000000000000000000000001');
        self::assertTrue($this->reread($order)->isRefunded());
    }

    public function testARefundMadeAtPayZenAfterADeferredCaptureIsWrittenOnce(): void
    {
        [$order, $debit] = $this->authorizedOrder();
        $this->capture($order, $debit, 40.0, 4000);
        $notification = $this->notificationOf($order, $this->credit($order, $debit, 'cccc0000000000000000000000000002', 1500));

        $this->wrapper()->processPaymentResponse($notification);
        $this->wrapper()->processPaymentResponse($notification);

        $refunds = $this->journal($order, PaymentTransactionType::REFUND);
        self::assertCount(1, $refunds);
        self::assertSame('15.000000', $refunds[0]->getAmount());
        self::assertCount(1, $this->journal($order, PaymentTransactionType::VOID), 'The refund releases nothing.');
        self::assertSame('25.000000', $this->refundable($order));
        self::assertTrue($this->reread($order)->isPaid(false));
    }

    private function assertCapturedReleasedAndRefundedOnce(Order $order, string $refundUuid): void
    {
        $captures = $this->journal($order, PaymentTransactionType::CAPTURE);
        self::assertCount(1, $captures);
        self::assertSame('40.000000', $captures[0]->getAmount());

        $voids = $this->journal($order, PaymentTransactionType::VOID);
        self::assertCount(1, $voids);
        self::assertSame('60.000000', $voids[0]->getAmount());

        $refunds = $this->journal($order, PaymentTransactionType::REFUND);
        self::assertCount(1, $refunds);
        self::assertSame('40.000000', $refunds[0]->getAmount());
        self::assertSame($refundUuid, $refunds[0]->getPspReference());
        self::assertTrue($refunds[0]->isSucceeded());
        self::assertSame('0.000000', $this->refundable($order));
    }

    private function refundable(Order $order): string
    {
        return $this->getService(PaymentTransactionTotalsReader::class)->forOrder((int) $order->getId())->refundable();
    }
}
