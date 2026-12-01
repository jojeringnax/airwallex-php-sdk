<?php

declare(strict_types=1);

namespace Jojeringnax\Airwallex\Resource\Payments;

use JsonSerializable;
use LogicException;
use SensitiveParameter;
use WeakMap;

/** Short-lived Payments Customer credential for an authorized browser handoff. */
final class CustomerClientSecret implements JsonSerializable
{
    /** @var WeakMap<object,mixed>|null */
    private static ?WeakMap $secrets = null;

    public function __construct(
        public readonly string $customerId,
        public readonly string $expiresAt,
        #[SensitiveParameter] string $clientSecret,
    ) {
        // Debuggers that inspect private properties still cannot see this credential.
        self::$secrets ??= new WeakMap();
        self::$secrets->offsetSet($this, $clientSecret);
    }

    /** @return array{customer_id:string,client_secret:string,expired_time:string} */
    public function expose(): array
    {
        $clientSecret = self::$secrets[$this] ?? null;
        if (!is_string($clientSecret)) {
            throw new LogicException('Customer client secret is unavailable.');
        }
        return [
            'customer_id' => $this->customerId,
            'client_secret' => $clientSecret,
            'expired_time' => $this->expiresAt,
        ];
    }

    /** @return array{customer_id:string,expired_time:string} */
    public function jsonSerialize(): array
    {
        return ['customer_id' => $this->customerId, 'expired_time' => $this->expiresAt];
    }

    /** @return array{customer_id:string,expired_time:string} */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /** @return array<string,never> */
    public function __serialize(): array
    {
        throw new LogicException('Customer client secrets cannot be serialized or queued.');
    }

    /** @param array<array-key,mixed> $data */
    public function __unserialize(#[SensitiveParameter] array $data): void
    {
        throw new LogicException('Customer client secrets cannot be restored.');
    }

    private function __clone()
    {
    }
}
