<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JsonSerializable;

/**
 * What the webhooks of a test lose in another API version. It compares every event with what Stripe would have sent for it in that version.
 *
 * It only knows the events of the test, and not which fields your application reads.
 *
 * @link https://docs.stripe.com/webhooks/versioning
 */
final readonly class WebhookUpgrade implements JsonSerializable
{
    /** How much of a value the report shows. */
    private const LONGEST_VALUE = 60;

    /**
     * @internal
     *
     * @param  list<string>  $types
     * @param  int  $missed  How many events there were before the test asked for this.
     * @param  Closure(): list<WebhookEvent>  $events
     */
    public function __construct(private string $version, private array $types, private int $missed, private bool $isBegun, private Closure $events) {}

    /**
     * The fields that are gone, those with a value first.
     *
     * @return list<LostField>
     */
    public function lostFields(): array
    {
        return $this->lost($this->compared());
    }

    /**
     * The fields that are still there, but say something else.
     *
     * @return list<ChangedField>
     */
    public function changedFields(): array
    {
        return $this->changed($this->compared());
    }

    /**
     * The types that your endpoint no longer gets.
     *
     * @return array<string, string|null> What each is called in the other version, or null when Stripe does not send it.
     */
    public function lostEvents(): array
    {
        return $this->lostTypes($this->compared());
    }

    /** All of it as text, to print or to keep. */
    public function report(): string
    {
        $events = $this->compared();
        $lost = $this->lost($events);
        $changed = $this->changed($events);
        $types = $this->lostTypes($events);
        $lines = [sprintf('Your webhooks in %s, compared with %s', $this->version, implode(' and ', $this->from($events)))];
        $lines[] = sprintf('%s of %s compared.', self::count(count($events), 'event'), self::count(count(array_unique(array_map(fn (WebhookEvent $event): string => $event->type, $events))), 'type'));
        if ($this->missed > 0) {
            $lines[] = self::count($this->missed, 'earlier event').' not compared, from before the first call of webhookUpgrade().';
        }
        if ([$lost, $changed, $types] === [[], [], []]) {
            return implode("\n", [...$lines, '', 'Nothing is lost.'])."\n";
        }

        if ($types !== []) {
            array_push($lines, '', 'Events that are no longer sent');
            foreach ($types as $type => $name) {
                $lines[] = "  {$type}".($name === null ? '' : ", which is now {$name}");
            }
        }
        $withValue = array_filter($lost, fn (LostField $field): bool => $field->value !== null);
        foreach (self::byEvents($withValue) as $of => $fields) {
            array_push($lines, '', "Lost in {$of}");
            foreach ($fields as $field) {
                $lines[] = "  {$field->path}".($field->since === null ? '' : " (since {$field->since})");
                $lines[] = '    was '.self::short($field->value);
                array_push($lines, ...($field->nowIn === null ? [] : ["    now in {$field->nowIn}"]));
            }
        }
        foreach (self::byEvents($changed) as $of => $fields) {
            array_push($lines, '', "Different in {$of}");
            foreach ($fields as $field) {
                $lines[] = "  {$field->path}";
                $lines[] = '    was '.self::short($field->before).', and is now '.self::short($field->after);
            }
        }
        foreach (self::byEvents(array_filter($lost, fn (LostField $field): bool => $field->value === null)) as $of => $fields) {
            array_push($lines, '', "Lost in {$of}, but empty in this test");
            foreach ($fields as $field) {
                $lines[] = "  {$field->path}".($field->since === null ? '' : " (since {$field->since})");
            }
        }

        $since = array_values(array_unique(array_filter(array_map(fn (LostField $field): ?string => $field->since, $lost))));
        sort($since);
        if ($since !== []) {
            array_push($lines, '', 'What Stripe says about it', ...array_map(fn (string $version): string => '  '.self::changelog($version), $since));
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * What the local server answers.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        // The first call only begins to compare. After that, nothing to compare must not look like nothing lost.
        $events = $this->isBegun ? $this->compared() : $this->events();

        return [
            'version' => $this->version,
            'comparedWith' => $this->from($events),
            'events' => count($events),
            'missedEvents' => $this->missed,
            'lostEvents' => (object) $this->lostTypes($events),
            'lostFields' => $this->lost($events),
            'changedFields' => $this->changed($events),
        ];
    }

    /** @return list<WebhookEvent> */
    private function events(): array
    {
        return array_values(array_filter(
            ($this->events)(),
            fn (WebhookEvent $event): bool => ! $event->isOnlyElsewhere() && (in_array('*', $this->types, true) || in_array($event->type, $this->types, true)),
        ));
    }

    /** @return non-empty-list<WebhookEvent> Without any, a test would pass that compares nothing. */
    private function compared(): array
    {
        $events = $this->events();
        if ($events === []) {
            $sent = array_unique(array_map(fn (WebhookEvent $event): string => $event->type, ($this->events)()));
            throw new StripeFakeException("There is no webhook to compare with {$this->version}. ".($sent === []
                ? 'Call webhookUpgrade() before your application does anything, and read the result after that.'
                : 'Stripe has only sent '.implode(', ', $sent).'.'));
        }

        return $events;
    }

    /**
     * @param  list<WebhookEvent>  $events
     * @return list<string>
     */
    private function from(array $events): array
    {
        $versions = array_values(array_unique(array_map(self::versionOf(...), $events)));
        sort($versions);

        return $versions;
    }

    /**
     * @param  list<WebhookEvent>  $events
     * @return array<string, string|null>
     */
    private function lostTypes(array $events): array
    {
        $lost = [];
        foreach ($events as $event) {
            $name = $event->in($this->version)->type;
            if (Outbox::isLater($event, $this->version)) {
                $lost[$event->type] = null;
            } elseif ($name !== $event->type) {
                $lost[$event->type] = $name;
            }
        }

        return $lost;
    }

    /**
     * @param  list<WebhookEvent>  $events
     * @return list<LostField>
     */
    private function lost(array $events): array
    {
        $all = [];
        foreach ($this->differences($events) as [$type, $difference]) {
            foreach ($difference->lost as ['path' => $path, 'value' => $value, 'nowIn' => $nowIn, 'since' => $since]) {
                $before = $all["{$difference->kind} {$path}"] ?? ['path' => $path, 'types' => [], 'value' => null, 'nowIn' => null, 'since' => null];
                $before['types'][$type] = $type;
                $before['since'] ??= $since;
                if (! EventDifference::isEmpty($value)) {
                    $before['value'] ??= $value;
                    // Only a place that has it in every event is the right one.
                    $before['nowIn'] = $before['nowIn'] === null ? $nowIn : array_values(array_intersect($before['nowIn'], $nowIn));
                }
                $all["{$difference->kind} {$path}"] = $before;
            }
        }
        $fields = [];
        foreach ($all as $name => $one) {
            $since = $one['since'] ?? $all[str_replace(' data.previous_attributes.', ' data.object.', $name)]['since'] ?? null;
            $fields[] = new LostField($one['path'], array_values($one['types']), $one['value'], $one['nowIn'][0] ?? null, $since);
        }
        usort($fields, fn (LostField $one, LostField $two): int => ($one->value === null) <=> ($two->value === null));

        return $fields;
    }

    /**
     * @param  list<WebhookEvent>  $events
     * @return list<ChangedField>
     */
    private function changed(array $events): array
    {
        $all = [];
        foreach ($this->differences($events) as [$type, $difference]) {
            foreach ($difference->changed as ['path' => $path, 'before' => $before, 'after' => $after]) {
                // Each status that has another name is a change of its own.
                $isWord = is_string($before) && is_string($after) && preg_match('/^[a-z_]+ [a-z_]+$/', "{$before} {$after}") === 1;
                $name = "{$difference->kind} {$path}".($isWord ? " {$before} {$after}" : '');
                $all[$name] ??= ['path' => $path, 'types' => [], 'before' => $before, 'after' => $after];
                $all[$name]['types'][$type] = $type;
            }
        }

        return array_map(fn (array $one): ChangedField => new ChangedField($one['path'], array_values($one['types']), $one['before'], $one['after']), array_values($all));
    }

    /**
     * @param  list<WebhookEvent>  $events
     * @return list<array{string, EventDifference}>
     */
    private function differences(array $events): array
    {
        $all = [];
        foreach ($events as $event) {
            if (! Outbox::isLater($event, $this->version)) {
                $all[] = [$event->type, new EventDifference($event, $event->in($this->version), self::versionOf($event), $this->version)];
            }
        }

        return $all;
    }

    private static function versionOf(WebhookEvent $event): string
    {
        $version = $event->decoded()->api_version ?? null;

        return is_string($version) ? $version : '';
    }

    /**
     * @template T of LostField|ChangedField
     *
     * @param  array<T>  $fields
     * @return array<string, non-empty-list<T>>
     */
    private static function byEvents(array $fields): array
    {
        $all = [];
        foreach ($fields as $field) {
            $all[implode(', ', $field->events)][] = $field;
        }

        return $all;
    }

    private static function short(mixed $value): string
    {
        $text = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return mb_strlen($text) > self::LONGEST_VALUE ? mb_substr($text, 0, self::LONGEST_VALUE).'...' : $text;
    }

    private static function count(int $number, string $what): string
    {
        return "{$number} {$what}".($number === 1 ? '' : 's');
    }

    /** Releases have a name since 2024-09-30.acacia, and a page with all their versions. */
    private static function changelog(string $version): string
    {
        $name = explode('.', $version)[1] ?? null;

        return 'https://docs.stripe.com/changelog/'.($name === null ? $version : "{$name}#{$version}");
    }
}
