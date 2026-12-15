<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Jobs;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;

final class JobSerializer extends Serializer
{
    public function decode(array $encodedEnvelope): Envelope
    {
        try {
            return parent::decode($encodedEnvelope);
        } catch (MessageDecodingFailedException $exception) {
            // Doctrine's receiver deletes messages when decoding throws this exception.
            return new Envelope(new UnreadableJob(
                base64_encode($encodedEnvelope['body']),
                $encodedEnvelope['headers'],
                $exception->getMessage(),
            ));
        }
    }
}
