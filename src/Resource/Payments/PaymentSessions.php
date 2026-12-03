<?php

declare(strict_types=1);

namespace Jojeringnax\Airwallex\Resource\Payments;

use SensitiveParameter;

final class PaymentSessions extends Resource
{
    protected function contractName(): string
    {
        return 'payment_sessions';
    }

    /**
     * Start an Apple Pay merchant validation session.
     *
     * @param array<string, mixed> $body
     * @return array<array-key, mixed>
     */
    public function start(#[SensitiveParameter] array $body): array
    {
        return $this->call('startPaymentSession', body: $body);
    }
}
