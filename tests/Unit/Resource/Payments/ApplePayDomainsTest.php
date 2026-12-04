<?php

declare(strict_types=1);

namespace Jojeringnax\Airwallex\Tests\Unit\Resource\Payments;

use Jojeringnax\Airwallex\Exception\ApiException;
use Jojeringnax\Airwallex\Exception\ValidationException;
use Jojeringnax\Airwallex\RetryPolicy;
use Jojeringnax\Airwallex\Tests\Support\HttpTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ApplePayDomainsTest extends HttpTestCase
{
    private const LOGIN = '{"token":"synthetic-token","expires_at":"2030-01-01T00:00:00Z"}';
    private const URL = 'https://api.sandbox.airwallex.com/api/v1/pa/config/applepay/registered_domains';

    #[DataProvider('accountSelections')]
    public function testDomainManagementPreservesAccountAndFullResponse(
        ?string $loginAccount,
        ?string $delegatedAccount,
    ): void {
        $current = ['items' => ['existing.example.test']];
        $afterAdd = ['items' => ['existing.example.test', 'checkout.example.test', 'temporary.example.test']];
        $afterRemoval = ['items' => ['existing.example.test', 'checkout.example.test'], 'extra' => 'kept'];
        $http = $this->scenario([
            [201, self::LOGIN],
            [200, json_encode($current, JSON_THROW_ON_ERROR)],
            [200, json_encode($afterAdd, JSON_THROW_ON_ERROR)],
            [200, json_encode($afterRemoval, JSON_THROW_ON_ERROR)],
            [200, json_encode($current, JSON_THROW_ON_ERROR)],
        ]);
        $client = $this->client($http, loginAccountId: $loginAccount);
        if ($delegatedAccount !== null) {
            $client = $client->forConnectedAccount($delegatedAccount);
        }
        $domains = $client->payments()->applePayDomains();
        $newDomains = ['checkout.example.test', 'temporary.example.test'];
        $reason = str_repeat('é', 500);

        self::assertSame($current, $domains->list());
        self::assertSame($afterAdd, $domains->add($newDomains));
        self::assertSame($afterRemoval, $domains->remove(['temporary.example.test'], $reason));
        self::assertSame($current, $domains->remove(['checkout.example.test']));

        self::assertCount(5, $http->requests);
        self::assertSame($loginAccount ?? '', $http->requests[0]->getHeaderLine('x-login-as'));
        self::assertSame('', $http->requests[0]->getHeaderLine('x-on-behalf-of'));
        foreach (array_slice($http->requests, 1) as $request) {
            self::assertSame('', $request->getHeaderLine('x-login-as'));
            self::assertSame($delegatedAccount ?? '', $request->getHeaderLine('x-on-behalf-of'));
            self::assertSame('2026-08-21', $request->getHeaderLine('x-api-version'));
            self::assertSame('Bearer synthetic-token', $request->getHeaderLine('Authorization'));
        }

        $list = $http->requests[1];
        self::assertSame('GET', $list->getMethod());
        self::assertSame(self::URL, (string) $list->getUri());
        self::assertSame('', $list->getHeaderLine('Content-Type'));
        self::assertSame('', (string) $list->getBody());
        $mutations = [
            2 => ['add_items', ['items' => $newDomains]],
            3 => ['remove_items', ['items' => ['temporary.example.test'], 'reason' => $reason]],
            4 => ['remove_items', ['items' => ['checkout.example.test']]],
        ];
        foreach ($mutations as $index => [$path, $body]) {
            $request = $http->requests[$index];
            self::assertSame('POST', $request->getMethod());
            self::assertSame(self::URL . '/' . $path, (string) $request->getUri());
            self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
            self::assertSame($body, json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR));
        }
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function accountSelections(): iterable
    {
        yield 'merchant login' => ['acct_selected', null];
        yield 'platform delegation' => [null, 'acct_delegated'];
    }

    /**
     * @param array<array-key, mixed> $domains
     */
    #[DataProvider('invalidMutations')]
    public function testDomainMutationRejectsInvalidInputBeforeLogin(
        string $operation,
        array $domains,
        ?string $reason,
    ): void {
        $http = $this->scenario([]);
        $resource = $this->client($http)->payments()->applePayDomains();

        try {
            // Deliberately pass invalid caller input to exercise runtime validation.
            $resource->{$operation}(...($operation === 'add' ? [$domains] : [$domains, $reason]));
            self::fail('Expected local validation to fail.');
        } catch (ValidationException) {
            self::assertSame([], $http->requests);
        }
    }

    /** @return iterable<string, array{string, array<array-key, mixed>, ?string}> */
    public static function invalidMutations(): iterable
    {
        yield 'no domains' => ['add', [], null];
        yield 'non-list domains' => ['add', [1 => 'checkout.example.test'], null];
        yield 'non-string domain' => ['remove', [12], null];
        yield 'empty domain' => ['remove', [''], null];
        yield 'more than 99 additions' => ['add', array_fill(0, 100, 'checkout.example.test'), null];
        yield 'reason beyond 500 characters' => ['remove', ['checkout.example.test'], str_repeat('é', 501)];
    }

    public function testDocumentedEmptyMutationResponsesCanBeFollowedByExplicitReads(): void
    {
        $http = $this->scenario([
            [201, self::LOGIN],
            [201, ''],
            [200, '{"items":["checkout.example.test"]}'],
            [201, ''],
            [200, '{"items":[]}'],
        ]);
        $domains = $this->client($http)->payments()->applePayDomains();

        self::assertSame([], $domains->add(['checkout.example.test']));
        self::assertCount(2, $http->requests);
        self::assertSame(['items' => ['checkout.example.test']], $domains->list());
        self::assertSame([], $domains->remove(['checkout.example.test']));
        self::assertCount(4, $http->requests);
        self::assertSame(['items' => []], $domains->list());
    }

    public function testListCanRetryWhileMutationsUseOneRequest(): void
    {
        $http = $this->scenario([
            [201, self::LOGIN],
            [503, '{"code":"internal_server_error"}'],
            [200, '{"items":[]}'],
            [500, '{"code":"internal_server_error"}'],
            [400, '{"code":"validation_error","source":"items"}'],
        ]);
        $retryPolicy = new RetryPolicy(maxAttempts: 3, sleeper: static function (int $delay): void {
        });
        $domains = $this->client($http, retryPolicy: $retryPolicy)->payments()->applePayDomains();

        self::assertSame(['items' => []], $domains->list());
        self::assertCount(3, $http->requests);
        self::assertSame(self::URL, (string) $http->requests[1]->getUri());
        self::assertSame(self::URL, (string) $http->requests[2]->getUri());

        try {
            $domains->add(['checkout.example.test']);
            self::fail('Expected the provider error without replay.');
        } catch (ApiException $error) {
            self::assertSame(500, $error->httpStatus());
            self::assertSame('internal_server_error', $error->providerCode());
            self::assertCount(4, $http->requests);
        }

        try {
            $domains->remove(['checkout.example.test']);
            self::fail('Expected the provider validation error.');
        } catch (ApiException $error) {
            self::assertSame(400, $error->httpStatus());
            self::assertSame('validation_error', $error->providerCode());
            self::assertSame('items', $error->providerSource());
            self::assertCount(5, $http->requests);
        }
    }
}
