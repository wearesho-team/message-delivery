# Message Delivery
[![Latest Stable Version](https://poser.pugx.org/wearesho-team/message-delivery/v/stable.png)](https://packagist.org/packages/wearesho-team/message-delivery)
[![Total Downloads](https://poser.pugx.org/wearesho-team/message-delivery/downloads.png)](https://packagist.org/packages/wearesho-team/message-delivery)
[![PHP Composer](https://github.com/wearesho-team/message-delivery/actions/workflows/php.yml/badge.svg?branch=master)](https://github.com/wearesho-team/message-delivery/actions/workflows/php.yml)
[![codecov](https://codecov.io/gh/wearesho-team/message-delivery/branch/master/graph/badge.svg)](https://codecov.io/gh/wearesho-team/message-delivery)

PHP 8.4+ contracts for sending messages and tracking delivery. One request represents
one wire operation. Each recipient gets its own attempt, even if the gateway returns
one ID for the entire batch.

3.0 is under development. See the [upgrade guide](UPGRADE.md) before changing
Composer constraints. Existing 2.x adapters need a compatible release.

## Send and record a report

This example uses an offline adapter and in-memory history. Replace them with an
account-bound adapter and durable repository for real sends.

```php
<?php

require 'vendor/autoload.php';

use Wearesho\Delivery as D;

$history = new D\History\MemoryRepository();
$sender = new D\History\Service(new D\StubService(), $history);
$request = new D\Request(
    $sender->scope(),
    'request-1',
    new D\Attempt('attempt-1', new D\Message('Hello', 'recipient')),
);
[$result] = $sender->submit($request);
assert($result->isAccepted());
assert(!$history->get('attempt-1')->status()->isDelivered());

$report = new D\DeliveryReceipt(
    new D\Reference($sender->scope(), $result->gatewayId),
    'hook:event-1',
    D\DeliveryStatus::Delivered,
    'DELIVRD',
    new DateTimeImmutable('2026-01-02T10:00:00Z'),
    channel: 'sms',
);
$outcome = $history->apply($report);
assert($outcome === D\History\ReceiptOutcome::Applied);
assert($history->get('attempt-1')->status()->isDelivered());
```

- [ServiceInterface](src/ServiceInterface.php) validates and submits to one provider
  and account. A [Scope](src/Scope.php) uses stable, non-secret aliases.
- [History\Service](src/History/Service.php) claims the whole request before I/O,
  records results as they arrive, then returns a list in input order.
  Direct adapter callers must drain the iterable and provide their own persistence.
- [StatusProviderInterface](src/StatusProviderInterface.php) and
  [WebhookParserInterface](src/WebhookParserInterface.php) are independent optional
  capabilities. Use the configured adapter for them. The history decorator only sends.
- [History\Item](src/History/Item.php) keeps the submission snapshot, effective
  gateway ID, current receipt and delivery/read times. A null result means the
  request is claimed and unresolved. A missing receipt gives delivery status Unknown.
- [Provider examples](UPGRADE.md#provider-examples) cover AlphaSMS, TurboSMS and Termii.
  The [executable fixtures](tests/ProviderExamplesTest.php) use synthetic data.

## Consume reports

Select the account from trusted configuration. Authenticate the exact bytes before
decoding a callback. Parse once and durably capture every normalized event before
acknowledging the provider. Keep a replayable inbox for events that precede an ID
binding. Store only safe codes and aliases in the report.

```php
/** @var D\WebhookParserInterface $parser */
$receipts = $parser->parse($body, $headers);
foreach ($receipts as $receipt) {
    $parser->scope()->assertMatches($receipt->reference->scope);
    $outcome = $history->apply($receipt);
    // Persist the outcome alongside the event in your inbox.
}
```

A lookup can return useful reports before encountering an inaccessible ID. Process
them incrementally. A transport or lookup error leaves delivery unconfirmed.

```php
/** @var D\StatusProviderInterface $provider */
try {
    foreach ($provider->lookup(...$references) as $receipt) {
        $provider->scope()->assertMatches($receipt->reference->scope);
        $outcome = $history->apply($receipt);
        // Handle unresolved outcomes exactly as for callbacks.
    }
} catch (D\LookupException $error) {
    $unresolved = $error->failed;
    // Investigate or reconcile only these references.
}
```

| Outcome | Meaning |
|---|---|
| Applied | State, timestamp or binding advanced |
| Ignored | Valid event supplied no stronger evidence |
| Duplicate | Already consumed the same scoped event and facts |
| Unmatched | No recorded result yet, or no known ID. Retain for reconciliation |
| Ambiguous | Missing required receiver or several possible attempts. Resolve before replay |
| Conflict | Inconsistent identifiers, event reuse or incompatible evidence. Inspect separately |

`Queued → Accepted → Sent → Partial` describes increasing pending evidence.
A report may skip steps. Delivered and Read are positive terminal outcomes.
Expired, Undelivered, Rejected, Failed and Cancelled are negative terminal outcomes.
A different terminal conflicts except for Delivered and Read, which are compatible.
Read confirms delivery without supplying its time. Late Delivered can fill that gap.
Repeated states may fill a missing time. The first known time is preserved.

## Checks

Run `composer install`, `composer lint` and `composer test`. Use `composer cover-xml`
with a coverage driver. Database adapters can extend
[Test\History\RepositoryTest](src/Test/History/RepositoryTest.php) in their own test
suite and supply an empty repository per test.

[MIT license](LICENSE)
