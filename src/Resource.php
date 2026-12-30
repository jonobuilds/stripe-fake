<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * The endpoints of a kind of object that is mostly what a request made it: create, retrieve, update, delete and list.
 *
 * What a request sends goes into the field of the same name. The rules of a kind are in its closures.
 *
 * @internal
 */
final readonly class Resource implements Endpoints
{
    /** Which paths there are. An update is a POST to the object. */
    private const ACTIONS = ['create' => 'POST ', 'list' => 'GET ', 'retrieve' => 'GET ', 'update' => 'POST ', 'delete' => 'DELETE '];

    /**
     * @param  string  $path  Such as /v1/coupons.
     * @param  string|null  $prefix  Of its IDs. Null for a random one without a prefix.
     * @param  string|null  $param  What Stripe calls the ID in the error about an unknown one.
     * @param  Closure(array<string, mixed>, RecordedRequest, ApiVersion): array<string, mixed>  $create  The fields of a new one, given the parameters.
     * @param  (Closure(array<string, mixed>, Record, RecordedRequest, ApiVersion): array<string, mixed>)|null  $update  Its fields afterwards, given the parameters.
     * @param  list<string>  $handled  Parameters without a field of the same name.
     * @param  array<string, string>  $filters  The field that each parameter of the list looks at.
     * @param  list<string>  $announced  Its events, such as created, updated and deleted.
     * @param  list<string>  $without  Actions that the fake or Stripe does not have.
     * @param  string  $called  What Stripe calls it in errors.
     * @param  string|null  $shownOnce  A secret that only the answer to the first request has.
     * @param  string|null  $eventName  What its events are called, when that is not its kind.
     * @param  (Closure(array<string, mixed>, array<string, mixed>): bool)|null  $isListed  Whether an object belongs in a list, given the parameters.
     * @param  (Closure(array<string, mixed>, array<string, mixed>): mixed)|null  $order  The time by which a list is in order, when that is not the one at which the objects were made.
     */
    public function __construct(
        private Library $library,
        private Events $events,
        private string $kind,
        private string $path,
        private ?string $prefix,
        private ?string $param,
        private Closure $create,
        private ?Closure $update = null,
        private array $handled = [],
        private array $filters = [],
        private array $announced = [],
        private array $without = [],
        private ?string $eventName = null,
        private ?Closure $isListed = null,
        private string $called = '',
        private ?string $shownOnce = null,
        private ?Closure $order = null,
    ) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $routes = [];
        foreach (self::ACTIONS as $action => $method) {
            $path = $method.$this->path.(in_array($action, ['create', 'list'], true) ? '' : '/{id}');
            if (! in_array($action, $this->without, true) && Specification::isEndpoint($path)) {
                $routes[$path] = fn (RecordedRequest $request, ApiVersion $version, string $id = ''): Response => match ($action) {
                    'create' => $this->create($request, $version, $path),
                    'list' => (new Lists($this->library))->list($request, $version, $path, $this->kind, $this->filters, $this->isListed, order: $this->order),
                    'retrieve' => $this->retrieve($request, $version, $path, $id),
                    'update' => $this->update($request, $version, $path, $id),
                    'delete' => $this->delete($request, $version, $path, $id),
                };
            }
        }

        return $routes;
    }

    private function create(RecordedRequest $request, ApiVersion $version, string $endpoint): Response
    {
        $given = Input::read($request, $version, $endpoint);
        $this->refuseUnknown($given, $request, $version);
        $values = ($this->create)($given, $request, $version);
        $id = is_string($values['id'] ?? null) ? $values['id'] : ($this->prefix === null ? substr(Id::make(''), 1, 8) : Id::make($this->prefix));
        $record = new Record($this->kind, $id, $request->account(), $values);
        $this->library->add($record);
        $this->announce('created', $record);
        $response = new Response(200, $record->toArray($version));
        if ($this->shownOnce !== null) {
            unset($record->values[$this->shownOnce]);
        }

        return $response;
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $endpoint, string $id): Response
    {
        Input::read($request, $version, $endpoint);

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    private function update(RecordedRequest $request, ApiVersion $version, string $endpoint, string $id): Response
    {
        $given = Input::read($request, $version, $endpoint);
        $record = $this->find($id, $request);
        $this->refuseUnknown($given, $request, $version);
        $before = clone $record;
        $record->values = $this->update === null ? Input::merge($record->values, $given) : ($this->update)($given, $record, $request, $version);
        if (in_array('updated', $this->announced, true)) {
            $this->events->changed($this->eventName('updated'), $before, $record);
        }

        return new Response(200, $record->toArray($version));
    }

    private function delete(RecordedRequest $request, ApiVersion $version, string $endpoint, string $id): Response
    {
        Input::read($request, $version, $endpoint);
        $record = $this->find($id, $request);
        $this->announce('deleted', $record);
        $this->library->forget($record);
        $gone = clone $record; // A discount goes on with a coupon that was deleted.
        $gone->isDeleted = true;

        return new Response(200, $gone->toArray($version));
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record($this->kind, $id, $request->account())
            ?? throw StripeError::noSuch(404, $this->called === '' ? str_replace('_', ' ', $this->kind) : $this->called, $id, $this->param);
    }

    private function announce(string $what, Record $record): void
    {
        if (in_array($what, $this->announced, true)) {
            $this->events->record($this->eventName($what), $record);
        }
    }

    private function eventName(string $what): string
    {
        return ($this->eventName ?? $this->kind).".{$what}";
    }

    /** @param  array<string, mixed>  $given */
    private function refuseUnknown(array $given, RecordedRequest $request, ApiVersion $version): void
    {
        foreach (array_keys($given) as $name) {
            if (! in_array($name, $this->handled, true) && ! Specification::has($this->kind, $name, $version)) {
                throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
            }
        }
    }
}
