# Upgrading from 2.4 to 3.0

## Compatibility

Keep the core on `^2.4` until every installed service, repository and downstream
interface implementation supports 3.0. Use `composer why wearesho-team/message-delivery`
to inventory consumers. Upgrade compatible constraints together and run
`composer update wearesho-team/message-delivery --with-all-dependencies` including
any adapter packages whose versions change. Check the resolved versions before use.
A library supporting both majors needs separate implementations for incompatible
interfaces and a test run under each major.

PHP 8.4 remains the minimum. The package now uses `DateTimeImmutable` directly.
Declare Carbon explicitly if your own code needs it.

| 2.x | 3.0 |
|---|---|
| `MessageInterface`, `Message`, `Options`, `balance()` | Same public contracts. Attempt snapshots copy text, recipient and nested scalar/null options. Convert objects to values first |
| `name()` | `scope()->provider` and a separate `scope()->account` alias |
| `send($message)` and `Batch\ServiceInterface::batch()` | Inject `SenderInterface` and receive `DispatchResult` snapshots. Use `submit(Request)` for explicit wire operations |
| `Batch\Service` and `Batch\ServiceTrait` | Removed. Group compatible messages into one request per actual call and validate all chunks first |
| `ResultInterface`, `Result` and `Result\Status` | `SubmissionResult` for intake, `DeliveryReceipt` for evidence. Read the message from the attempt |
| `status()->isSuccess()` | `$result->submission?->isAccepted()` for recorded acceptance. `$item->status()->isDelivered()` for delivery. Keep attempt limits independent of delayed receipts |
| `History\ItemInterface`, numeric history primary key | Immutable `History\Item` read by attempt ID. Keep database primary keys internal |
| `add/batch/update/getByResultId/getById` | `claim/record/apply/get`. Use the repository conformance suite for replacements |
| `StubService` reporting delivery | Offline acceptance with a deterministic gateway ID. Apply explicit reports in tests |

## Ordinary SMS

Configure `new D\Sender($adapter, $repository)` at the composition root and inject
`D\SenderInterface` in consumers. A compatible queued implementation can use the
same binding. Only use the low-level API below for explicit caller-owned identities.
All snippets use `use Wearesho\Delivery as D;`.

```php
function notify(D\SenderInterface $sender, D\Message $first, D\Message $second): array
{
    $one = $sender->send(new D\Message('Hello', '+12025550101'));
    return [$one, ...$sender->batch([$first, $second])];
}
```

A synchronous snapshot holds the submission result, including a proven NotSent.
Queued snapshots are provisional until the outer transaction commits. They have
no submission. Read `$repository->get($id)?->status()` on the writer and derive
the stage with `$status->stage()`. Keep queued rows out of matching and reject
recording before claim. Preserve current evidence and record each effective
transition atomically. See [event delivery](README.md#effective-status).

The sender materializes and validates a complete batch before dispatch. Invalid
input throws directly. Rejection or missing results remain per-item outcomes.
On `SubmissionInterrupted`, `attemptIds` is in input order. `completed` maps original
zero-based positions to results of finished requests. Read history separately for
`interrupted` positions, since partial results can survive a failure. `unstarted`
lists positions in later requests. Inspect `getPrevious()` for the cause. Never
retry the entire batch. An admission transaction can have an uncertain commit.
Recover ready work and reconcile claims before any further action.

Implement `RequestPlannerInterface::planRequests(array $attempts)` on a scoped
adapter to support the high-level sender. Keep IDs and original messages intact.
Add correlation keys, group and split into requests with unique IDs. Core checks
scope, message integrity, plan-wide client ID uniqueness, exact coverage and each
adapter's preflight. Generating IDs can consume sequence numbers even on failure.

## Adapter contract

1. Build `Attempt` values with unique, stable string IDs. Use one attempt per
   recipient per submission. Group by provider, account, endpoint, compatible
   options and size. Give each chunk its own stable request ID. Distinguish the
   request from any logical notification covering several attempts.
2. Implement pure `validate()`. Reject bad scope, unsupported channels, missing
   correlation keys, invalid receiver normalization and oversized requests with
   `InvalidArgumentException`. Preflight every chunk before the first send.
   In `submit()` validate before returning a stream. Put `yield` in a separate
   method to keep preflight eager. Never split inside the transport.
3. Return exactly one result per attempt ID. Preserve an actual gateway ID as a
   string or use null. Use Rejected for explicit refusal, NotSent only for a
   proven non-send, Unknown for indeterminate results. A timeout, malformed
   success or absent result can hide acceptance. Reconcile before any retry.
4. `History\Service` refuses repeated claims and foreign or duplicate results.
   For an incomplete stream, it records Unknown for missing results. If the
   adapter throws it also propagates the error. Inspect recorded attempts before
   taking further action. A storage failure can leave an unresolved claim.
5. For lookup, check every reference and required key before returning the
   iterable. Yield only verified matches. Throw `LookupException` with failed
   references after good results. Authenticate callbacks before returning any
   receipts. Header names are case insensitive. Reject ambiguous credentials with
   `AuthenticationException`. Use the package `Exception` for malformed responses.

## Provider examples

The snippets use `use Wearesho\Delivery as D;` and synthetic values. They show
mapping after validation and authentication. No provider SDK ships in core.

### AlphaSMS

```php
$scope = new D\Scope('alphasms', 'example');
$attempt = new D\Attempt('a', new D\Message('Hi', 'recipient'), clientId: '12345');
$request = new D\Request($scope, 'request-a', $attempt);
$result = new D\SubmissionResult('a', D\SubmissionStatus::Accepted, '98765');
$ref = new D\Reference($scope, gatewayId: '98765', clientId: '12345');
$report = new D\DeliveryReceipt(
    $ref, 'hook:example-a', D\DeliveryStatus::Partial, 'PARTIALLY DELIVERED',
    new DateTimeImmutable('2026-01-02T10:00:00+02:00'),
);
```

Allocate a canonical numeric client `id` unique across the account. Validate its
range before encoding a JSON number. [Status lookup](https://docs.alphasms.ua/api/json/message_status/)
uses that client ID. Keep `msg_id` as the gateway ID. An intake refusal can use
`new D\Reference($scope, clientId: '12345')` alone.
Verify [X-Signature](https://docs.alphasms.ua/api/json/webhook/) against SHA-256
of the original body followed by the key. Map the actual status and offset-aware
`updated` field. A true boolean can accompany partial delivery.

### TurboSMS

```php
$scope = new D\Scope('turbosms', 'example');
$route = [D\Options::CHANNEL => ['viber', 'sms']];
$request = new D\Request(
    $scope,
    'sequence-01',
    new D\Attempt('a', new D\Message('Hi', 'first', $route)),
    new D\Attempt('b', new D\Message('Hi', 'second', $route)),
);
$accepted = new D\SubmissionResult('a', D\SubmissionStatus::Accepted, 'gw-a');
$refused = new D\SubmissionResult('b', D\SubmissionStatus::Rejected, reason: 'invalid_recipient');
$report = new D\DeliveryReceipt(
    new D\Reference($scope, 'gw-a'), 'hook:17', D\DeliveryStatus::Delivered, 'DELIVRD',
    channel: 'sms',
);
```

Inspect each recipient of a [mixed response](https://turbosms.ua/ua/api.html).
Use `sequence_id` only where the method supports it. A duplicate request needs
the original results. Keep the [event ID](https://turbosms.ua/en/callback.html)
separate from `data.message_id`. Verify the configured signature and additional
authentication. Map the actual channel and parse `dlr_date` in Europe/Kyiv.
Poll using gateway IDs. Access error 414 belongs in `LookupException`.

### Termii

```php
$scope = new D\Scope('termii', 'example');
$request = new D\Request(
    $scope,
    'request-t',
    new D\Attempt('t1', new D\Message('Hi', '+12025550101'), recipientKey: '12025550101'),
    new D\Attempt('t2', new D\Message('Hi', '+12025550102'), recipientKey: '12025550102'),
);
$id = '90000000000000000000001';
$first = new D\SubmissionResult('t1', D\SubmissionStatus::Accepted, $id);
$second = new D\SubmissionResult('t2', D\SubmissionStatus::Accepted, $id);
$report = new D\DeliveryReceipt(
    new D\Reference($scope, $id, recipientKey: '12025550102'),
    'hook:example-t2', D\DeliveryStatus::Sent, 'Message Sent',
);
```

Prefer [message_id_str](https://developers.termii.com/messaging-api) and decode
JSON with `JSON_BIGINT_AS_STRING`. Reject floating-point identifiers. If one
response supplies a shared ID, require a normalized receiver on each attempt and
report. Split repeated receivers across chunks. Validate the [outbound event](https://developers.termii.com/events-and-reports)
using X-Termii-Signature and HMAC-SHA512 on the original payload. Match `message_id`
and `receiver`. Treat `sent_at` as a send time. A request ID alone cannot
deduplicate different recipients or different lifecycle events.

## Durable history

- Reserve all attempts atomically before transport. Enforce unique attempt IDs,
  request identity per scope at the request level and non-null client IDs per
  scope. One request owns many attempts. Allow repeated gateway IDs. Keep
  identifier comparisons case-sensitive and lossless.
- Store the result once. Keep the effective gateway binding separate. After an
  Unknown or Accepted result without a gateway ID, a verified client match can
  bind a previously unused gateway ID from concrete evidence. Keep the original
  submission outcome. Require all supplied identifiers to agree. Once a gateway
  ID is known, only an unresolved sibling in the same request can defer matching
  for that ID. A pending attempt in another request cannot excuse an ID mismatch.
- Apply under a transaction. Serialize competing claims and receipt updates,
  including gateway recovery. Deduplicate by provider, account and event ID.
  Use a stable source-prefixed fingerprint of normalized facts where no event ID
  exists. Include receiver, identifiers, status, channel, provider time and safe
  detail. Exclude retry counters and local capture time. Preserve original
  normalized events and capture times in the inbox. See [receipt outcomes](README.md#consume-reports).
- Keep existing data readable during conversion. Assign internal attempt and
  request IDs separately from historical gateway IDs. Preserve the old status and
  timestamps. Map explicitly documented acceptance to Accepted. Only confirmed
  delivery/read evidence should populate those states. Keep unclear outcomes
  Unknown. Exclude unverified account aliases, synthetic identifiers and ambiguous
  joins from automatic matching. Never resend to reconstruct missing history.
