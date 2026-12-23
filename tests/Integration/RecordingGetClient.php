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

use PayzenEmbedded\LyraClient\LyraTransactionGetWrapper;

/**
 * The history refresh with the platform replaced by a script: it lists the transactions it was given
 * for the order, and answers Transaction/Get with the one of the list. Nothing here reaches a network.
 */
final class RecordingGetClient extends LyraTransactionGetWrapper
{
    /** @var list<array<string, mixed>> the transactions the platform holds for the order */
    public array $listed = [];

    public function post($target, $array)
    {
        if ('V4/Order/Get' === $target) {
            return ['status' => 'SUCCESS', 'answer' => ['transactions' => $this->listed]];
        }

        if ('V4/Transaction/Get' === $target) {
            foreach ($this->listed as $transaction) {
                if ($transaction['uuid'] === $array['uuid']) {
                    return ['status' => 'SUCCESS', 'answer' => $transaction];
                }
            }
        }

        throw new \LogicException('Unexpected call to '.$target);
    }
}
