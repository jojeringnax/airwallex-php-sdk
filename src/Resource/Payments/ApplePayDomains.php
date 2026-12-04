<?php

declare(strict_types=1);

namespace Jojeringnax\Airwallex\Resource\Payments;

use SensitiveParameter;

final class ApplePayDomains extends Resource
{
    protected function contractName(): string
    {
        return 'apple_pay_domains';
    }

    /** @return array<array-key, mixed> */
    public function list(): array
    {
        return $this->call('listApplepayRegisteredDomains');
    }

    /**
     * @param list<string> $domains
     * @return array<array-key, mixed>
     */
    public function add(#[SensitiveParameter] array $domains): array
    {
        return $this->call('applepayRegisteredDomainsAddItems', body: ['items' => $domains]);
    }

    /**
     * @param list<string> $domains
     * @return array<array-key, mixed>
     */
    public function remove(#[SensitiveParameter] array $domains, #[SensitiveParameter] ?string $reason = null): array
    {
        $body = ['items' => $domains];
        if ($reason !== null) {
            $body['reason'] = $reason;
        }
        return $this->call('applepayRegisteredDomainsRemoveItems', body: $body);
    }
}
