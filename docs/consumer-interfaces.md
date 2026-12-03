# Consumer interfaces

Accepted public contract for [#6](https://github.com/jojeringnax/airwallex-php-sdk/issues/6). Use this reference when designing or reviewing SDK signatures and payload handling. The conventions constrain future implementation; runnable consumer recipes follow package implementation.

[Planning](planning.md) owns capability scope, [architecture](architecture.md) owns dependencies and runtime support, and [API contracts](api-contracts.md) owns the provider baseline (`2026-08-21`).

## Interface conventions

Use resource-oriented synchronous methods with provider-shaped associative array bodies and responses. This keeps native field names visible and accommodates payment-method-specific fields without a large DTO hierarchy. Application responsibilities follow [state ownership](architecture.md#state-and-persistence-ownership).

| Concern | Contract |
| --- | --- |
| Resource access | `$client->billing()->subscriptions()` and `$client->payments()->paymentIntents()`; lower camel case PHP methods, native snake case payload keys |
| Operations | `create(array $body): array`, `retrieve(string $id): array`, `update(string $id, array $body): array`, `list(array $query = []): array`; named actions such as `cancel`, `capture`, `confirm`, `verify` only where the endpoint exists. A bodyless action takes only the ID. |
| Local identity | Application stores opaque remote ID strings with environment, owning organization/account and local identity. Local-ID resolution belongs to the application. Billing and Payments customers are distinct. |
| Optional fields | Omitted array key stays omitted. Explicit `null` is serialized as JSON null only where the endpoint permits it. `false`, `0`, `''` and `[]` are preserved, never filtered by truthiness. Use `new stdClass()` for an empty JSON object, `[]` for an empty JSON array. Response key absence differs from a present null; use `array_key_exists` when that matters. By default, populated JSON objects decode to associative arrays; nested empty objects return `stdClass`. |
| Object shape evidence | The optional final `Client` constructor parameter `bool $preserveResponseObjects = false`, when true, selects `stdClass` for every nested response object in both resource families. `WebhookEvent::toArray(bool $preserveObjects = false): array` offers the same opt-in view. Root envelopes remain arrays. This additive choice preserves the released array API while making numeric-key objects distinguishable from lists; see [object shape and proof limits](payload-precision.md#object-shape-and-proof-limits). |
| Decimal input | Money/decimal fields use base-10 strings, e.g. `'19.90'`; reject PHP floats at documented decimal paths. Endpoint-aware encoding writes these as exact JSON numbers where the schema requires numbers. Subscription Update custom charge/credit amounts remain JSON strings as required by their schema; see [financial controls](billing-resources.md#choosing-subscription-financial-controls). It must never globally convert numeric-looking strings: IDs, metadata and other string fields remain strings. |
| Decimal output | Known decimal fields, including integer-valued monetary amounts, return strings. Known integer counts use PHP integers within range; oversized integers return strings. Unknown numeric fields retain their original JSON numeric text as strings. Unknown strings and arrays retain their values/shape. Lossless parsing occurs before any float conversion. |
| Amount arithmetic | Provider amounts use major units plus a separate currency string. Consumers use decimal arithmetic; the SDK does not calculate proration, tax or currency conversion. See [payload precision](payload-precision.md) for codec validation and arithmetic boundaries. |
| Timestamps | Timezone-bearing ISO8601 strings for API fields; preserve fractional precision and offset. Webhook header timestamps retain their exact millisecond string for verification. |
| Unknown fields/values | Preserve additional response keys and unknown status/event strings. Decode unknown strings unchanged; consumers interpret them. Requests are checked against implemented operation schemas; new request fields require contract review before decimal/null semantics can be promised. |
| Mutation identity | Consumers supply and durably associate each documented `request_id` with the intended action; the SDK never silently generates/replaces it. Bodyless endpoints without request identity do not gain an invented field. Automatic mutation replay stays disabled until endpoint safety is verified in [#15](https://github.com/jojeringnax/airwallex-php-sdk/issues/15). |
| Responses | Return resource/list envelopes as arrays, preserving nullable fields and provider pagination. Each call performs its named operation. HTTP/error metadata is exposed through exceptions on failure. |

[Apple Pay merchant sessions](payments-contracts.md#apple-pay-merchant-sessions) use browser JSON types for successful responses, including numeric timestamps and nested objects.

`payments()->customers()->generateClientSecret(string $id)` returns a [short-lived credential](payments-contracts.md#instruments-confirmation-and-continuation) with explicit browser disclosure.

These choices establish the future public surface before an initial release. Once shipped, changes follow the [compatibility and release policy](release-policy.md), including its release gates. Resource contracts determine operation coverage.

## Subordinate reads

Billing item and line-item reads use the direct methods accepted in [#61](https://github.com/jojeringnax/airwallex-php-sdk/issues/61#issuecomment-6749286212):

| Resource | Accepted signatures |
| --- | --- |
| `subscriptions()` | `retrieveItem(string $id, string $itemId): array`, `listItems(string $id, array $query = []): array` |
| `invoices()` | `retrieveLineItem(string $id, string $itemId): array`, `listLineItems(string $id, array $query = []): array` |
| `transactions()` | `retrieve(string $id): array`, `list(array $query): array`; exactly one `invoice_id` or `credit_note_id` is required in the query |

The direct resource structure keeps item reads discoverable alongside the parent operations. Each item/line-item call retains the explicit parent ID; individual item reads also take the item ID. Billing Transaction retrieval instead takes its transaction ID, and transaction lists require the parent in the query. Responses remain native arrays, and list calls return one bookmark-paginated page. The names and parameter shapes follow the shared compatibility policy once released. See the [executed item-read recipe](../examples/billing-item-reads.php) for all four calls and [Billing resources](billing-resources.md) for schema provenance and remaining provider evidence.

For implemented environment, token, transport, retry and diagnostic behavior, see [client configuration](client-configuration.md), which owns the accepted optional clock and opt-in read-retry behavior for [#60](https://github.com/jojeringnax/airwallex-php-sdk/issues/60).

## Workflow references

The [advanced Billing extension](planning.md#advanced-billing-extension) adds `billing()->coupons()` with the standard create/retrieve/list/update signatures. Supporting `invoices()` writes use standard create/update, `addLineItems(string $id, array $body): array`, `updateLineItems(string $id, array $body): array`, and bodyless `finalize(string $id): array`. [Coupon usage](billing-resources.md#coupons-and-one-off-invoice-application) owns request conditions, examples and unreleased availability.

The same extension's `billing()->creditNotes()` follows standard create/retrieve/list, explicit-parent line-item creation/reads, `finalize(string $id, array $body): array` and bodyless `void(string $id): array`. The [Credit Note contract](billing-resources.md#credit-note-adjustments) distinguishes draft creation, Invoice credit, original-method refunds and out-of-band adjustments.
The [tax extension](billing-resources.md#tax-controls) uses existing provider-shaped arrays: exact-string manual percentages and boolean automatic-tax flags. It introduces no tax calculator or new resource accessor. Applications select their approved mode and prepare location, category and registration prerequisites.

The [Meter/Usage Event extension](billing-resources.md#usage-meters-and-events) adds `billing()->meters()` with standard CRUD, bodyless archive/restore, and `listSummaries(string $id, array $query): array`. `billing()->usageEvents()` provides `ingest(array $body): array`, `batchIngest(array $body): array` and `void(array $body): array`. Selected empty 202 acknowledgements return `[]`; they report no per-event or aggregation success. Applications own durable merchant event identities and asynchronous recovery.

The [Rate Card extension](billing-resources.md#versioned-rate-cards) adds `billing()->rateCards()` with standard create/retrieve/list/update and explicit-parent version/item methods. Read versions are PHP int32 integers; subscription/checkout item pins use native integer `rate_card_version`. Publishing a version is independent of an existing subscription's explicit pin change.

Read the relevant [consumer example](consumer-examples.md) when implementing or reviewing a workflow:

| Work | Reference |
| --- | --- |
| Client construction, token cache and direct/delegated account context | [Initialization](consumer-examples.md#initialization-and-account-contexts) |
| Customer linkage, checkout business/UI modes | [Customer and checkout](consumer-examples.md#customer-linkage-and-checkout) |
| Saved instruments, direct subscriptions, provider/local trials | [Instrument and subscription](consumer-examples.md#saved-instrument-and-direct-subscription) |
| Plan/quantity changes, cancellation, invoice links, recovery | [Subscription changes](consumer-examples.md#changes-cancellation-and-invoice-access) |
| Individual Subscription/Invoice items and explicit pages | [Item reads](consumer-examples.md#subscription-items-and-invoice-line-items) |
| Payment creation, authorization, capture, cancellation, refunds | [Standalone Payments](consumer-examples.md#standalone-payments) |
| List envelopes, pagination and typed exceptions | [Pagination and failures](consumer-examples.md#pagination-and-failures) |
| Raw-body verification and event decoding | [Webhook boundary](consumer-examples.md#webhook-boundary) |

## Provider evidence

The example fields and actions were reviewed on 2026-11-08 against official selected-version metadata for [Customers](https://www.airwallex.com/docs/api/billing/billing_customers), [Subscriptions](https://www.airwallex.com/docs/api/billing/subscriptions), [Checkouts](https://www.airwallex.com/docs/api/billing/billing_checkouts), [Consents](https://www.airwallex.com/docs/api/payments/payment_consents), [Intents](https://www.airwallex.com/docs/api/payments/payment_intents) and [Refunds](https://www.airwallex.com/docs/api/payments/refunds), each reporting `currentVersion=2026-08-21`.

Billing and Payments implementations, sanitized contract fixtures and runnable recipes follow these interfaces; see [Billing resources](billing-resources.md), [Payments contracts](payments-contracts.md) and [usage](usage.md) for coverage. Remaining provider observations belong to [supplemental Sandbox validation #42](https://github.com/jojeringnax/airwallex-php-sdk/issues/42). The [Billing capability reference](billing-capabilities.md#delivery-and-evidence-gates) separates documented SDK behavior from invoice-link-refresh, schedule-reversal and account-specific observations under the [completion rule](release-policy.md#documentation-based-completion).

## Account reconciliation reads

Use the client configured for the owning merchant account. All methods return provider-shaped arrays via the same exact-decimal decoder and request validation. Lists return one provider page. The [account reads inventory](api-contracts.md#account-reconciliation-reads) describes filters, cursor formats and permissions.

```php
$dispute = $client->payments()->paymentDisputes()->retrieve($disputeId);
$deposits = $client->deposits()->list(['page_num' => 0, 'page_size' => 100]);

$settlement = $client->finance()->settlements()->retrieve($settlementId);
$records = $client->payments()->settlementRecords()->list(['settlement_id' => $settlementId]);
$wallet = $client->finance()->balanceHistory()->list(['account_type' => 'cash', 'currency' => 'EUR', 'page' => '0']);
$bankTransfer = $client->finance()->transfers()->retrieve($payoutSourceId);
```

Use dispute `list($query = [])` with an updated-time overlap to recover missed observations. Use deposit `retrieve($id)` to refresh known deposits whose original creation window has passed. Keep settlement and bank transfer IDs independently. When a wallet row has source type `PAYOUT` and a source ID, use that ID to look up the transfer. Preserve missing links, exact currencies and provider lifecycle values when ingesting the records.
