<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

/** Offline test double. Delivery still requires an explicit receipt. */
final readonly class StubService implements ServiceInterface
{
    public function __construct(private Scope $scope = new Scope('stub', 'default'))
    {
    }

    public function scope(): Scope
    {
        return $this->scope;
    }

    public function balance(): BalanceInterface
    {
        return new Balance(0, 'USD');
    }

    public function validate(Request $request): void
    {
        $this->scope->assertMatches($request->scope);
    }

    public function submit(Request $request): array
    {
        $this->validate($request);
        return array_map(
            static fn(Attempt $attempt) => new SubmissionResult(
                $attempt->id,
                SubmissionStatus::Accepted,
                'stub-' . $attempt->id,
            ),
            $request->attempts,
        );
    }
}
