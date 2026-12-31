<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use Stripe\Exception\InvalidRequestException;

/**
 * Tells every story with a customer of its own, and asks the application at each step.
 *
 * @internal
 */
final readonly class AccessCheck
{
    /**
     * @param  Closure(string, string): AccessStory  $begin  Given the subscription and the name of the story.
     * @param  Closure(string): (Subscription|null)  $find
     * @param  Closure(): mixed  $subscribe
     * @param  Closure(string, string): mixed  $hasAccess
     * @param  (Closure(): mixed)|null  $deliver
     * @param  array<string, bool|null>  $choices  By the name that an AccessStep gives them.
     * @param  bool  $travels  Whether the clock of the application moves along.
     */
    public function __construct(private Closure $begin, private Closure $find, private Closure $subscribe, private Closure $hasAccess, private ?Closure $deliver, private array $choices, private bool $travels) {}

    /**
     * @param  list<string>|null  $stories  Those that fit the subscription when null.
     * @return list<AccessStep>
     */
    public function run(?array $stories): array
    {
        if ($stories === []) {
            throw new StripeFakeException('checkAccess() got no stories, so it would check nothing. Leave the stories out for all of them, or choose from: '.implode(', ', AccessStory::ALL).'.');
        }
        $steps = [];
        $subscription = null;
        if ($stories === null) {
            $subscription = $this->subscribe();
            $stories = $subscription->status === 'trialing' ? AccessStory::ALL : array_values(array_diff(AccessStory::ALL, AccessStory::OF_TRIALS));
        }
        foreach ($stories as $name) {
            $subscription ??= $this->subscribe();
            $story = ($this->begin)($subscription->id, $name);
            while ($story->goesOn()) {
                if ($this->deliver !== null) {
                    ($this->deliver)();
                }
                $steps[] = $this->ask($story->expects(), $subscription);
            }
            $subscription = null;
        }

        return $steps;
    }

    private function subscribe(): Subscription
    {
        try {
            $id = ($this->subscribe)();
        } catch (InvalidRequestException $refusal) {
            // Such as the end of a trial that the application reckons from its own clock.
            throw $this->travels || ! str_contains($refusal->getMessage(), 'in the future') ? $refusal
                : new StripeFakeException("Stripe refused a time that your application sent: {$refusal->getMessage()} The stories before this one took months, and the clock of your application did not move. Pass travel, such as \$this->travelTo(...) in Laravel.", previous: $refusal);
        }

        return (is_string($id) ? ($this->find)($id) : null)
            ?? throw new StripeFakeException('subscribe has to return the ID of the subscription that your application has made, such as sub_123, and not '.(is_string($id) ? "'{$id}'" : get_debug_type($id)).'.');
    }

    private function ask(AccessStep $step, Subscription $subscription): AccessStep
    {
        $says = ($this->hasAccess)($subscription->customer, $subscription->id);
        if (! is_bool($says)) {
            throw new StripeFakeException('hasAccess has to return true or false, and not '.get_debug_type($says).'.');
        }

        return new AccessStep($step->story, $step->happened, $step->status, $step->choice === null ? $step->access : $this->choices[$step->choice] ?? null, $step->choice, $says);
    }

    /**
     * What a test shows when the two differ.
     *
     * @param  list<AccessStep>  $steps
     */
    public function describe(array $steps): string
    {
        $lines = ['Your application and Stripe disagree about who has access.'];
        $wrong = array_filter($steps, fn (AccessStep $step): bool => $step->isWrong());
        foreach (array_unique(array_map(fn (AccessStep $step): string => $step->story, $wrong)) as $story) {
            $lines[] = '';
            $lines[] = "  {$story}";
            foreach ($steps as $step) {
                if ($step->story === $story) {
                    $lines[] = sprintf('  %s %s (%s): %s', $step->isWrong() ? '✗' : ($step->access === null ? '-' : '✓'), $step->happened, $step->status, $this->verdict($step));
                }
            }
        }
        $lines[] = '';
        if ($this->deliver === null) {
            $lines[] = 'Your application got no webhooks. If it needs them, send them with deliver.';
        }
        $chosen = array_unique(array_filter(array_map(fn (AccessStep $step): ?string => $step->choice, $wrong)));
        $lines[] = $chosen === [] ? 'Stripe says who has access: https://docs.stripe.com/billing/subscriptions/webhooks' : 'You decided about '.implode(' and ', $chosen).' yourself, in the call of checkAccess().';

        return implode("\n", $lines)."\n";
    }

    private function verdict(AccessStep $step): string
    {
        $has = $step->hasAccess === true ? 'has access' : 'has no access';

        return match (true) {
            $step->isWrong() => $step->hasAccess === true ? 'still has access, and should not' : 'has no access, and should',
            $step->access === null => "{$has}. Stripe leaves this to you. Check it with {$step->choice}: true or false",
            default => $has,
        };
    }
}
