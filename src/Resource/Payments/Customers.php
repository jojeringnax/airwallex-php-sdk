<?php

declare(strict_types=1);

namespace Jojeringnax\Airwallex\Resource\Payments;

use Jojeringnax\Airwallex\Exception\ProtocolException;
use Jojeringnax\Airwallex\Exception\ValidationException;
use Jojeringnax\Airwallex\Internal\Schema\Validator;
use SensitiveParameter;

final class Customers extends Resource
{
    protected function contractName(): string
    {
        return 'customers';
    }

    /**
     * @param array<string, mixed> $body
     * @return array<array-key, mixed>
     */
    public function create(#[SensitiveParameter] array $body): array
    {
        return $this->call('createCustomer', body: $body);
    }

    /** @return array<array-key, mixed> */
    public function retrieve(#[SensitiveParameter] string $id): array
    {
        return $this->call('retrieveCustomer', ids: ['id' => $id]);
    }

    public function generateClientSecret(#[SensitiveParameter] string $id): CustomerClientSecret
    {
        $response = $this->call('generateClientSecret', ids: ['id' => $id]);
        $secret = $response['client_secret'] ?? null;
        $expiry = $response['expired_time'] ?? null;
        if (!is_string($secret) || trim($secret) === '' || !is_string($expiry)) {
            throw new ProtocolException('Airwallex Customer client secret or expiration is missing or invalid.');
        }
        try {
            Validator::timestamp($expiry);
        } catch (ValidationException) {
            throw new ProtocolException('Airwallex Customer client secret expiration is invalid.');
        }
        return new CustomerClientSecret($id, $expiry, $secret);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<array-key, mixed>
     */
    public function list(#[SensitiveParameter] array $query = []): array
    {
        return $this->call('listCustomers', query: $query);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<array-key, mixed>
     */
    public function update(#[SensitiveParameter] string $id, #[SensitiveParameter] array $body): array
    {
        return $this->call('updateCustomer', ids: ['id' => $id], body: $body);
    }
}
