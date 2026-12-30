<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use stdClass;

/**
 * The apps that an application puts on its readers: files, their versions, groups of readers and plans to install them.
 *
 * Follows the specification and the documentation. Stripe only gives these endpoints to accounts that asked for them, so they were not compared.
 * No reader installs anything, so every count stays 0, which is what Stripe says when it has none.
 *
 * @internal
 *
 * @link https://docs.stripe.com/terminal/features/apps-on-devices/overview
 */
final readonly class TerminalUpdates implements Endpoints
{
    private const PATH = '/v1/terminal';

    private const VERSION = 'terminal.device_asset_version';

    private const ASSET = 'terminal.device_asset';

    private const GROUP = 'terminal.device_deploy_group';

    private const PLAN = 'terminal.deploy_plan';

    private Resource $assets;

    private Resource $versions;

    private Resource $groups;

    private Resource $plans;

    private DeployCounts $counts;

    public function __construct(private Library $library, Events $events)
    {
        $path = self::PATH;
        $this->counts = new DeployCounts($library);
        $this->assets = new Resource($library, $events, self::ASSET, "{$path}/device_assets", 'tmda', null, create: $this->asset(...), filters: ['type' => 'type'], called: 'device_asset');
        $this->versions = new Resource(
            $library, $events, self::VERSION, "{$path}/device_asset_versions", 'tmdav', null,
            create: $this->version(...), update: $this->review(...), handled: ['app_review'], filters: ['device_asset' => 'device_asset'], called: 'device_asset_version',
        );
        $this->groups = new Resource(
            $library, $events, self::GROUP, "{$path}/device_deploy_groups", 'tmddg', null,
            create: $this->group(...), filters: ['is_default' => 'is_default', 'device_type' => 'compatible_device_types'], without: ['delete', 'list'], called: 'device_deploy_group',
        );
        $this->plans = new Resource(
            $library, $events, self::PLAN, "{$path}/deploy_plans", 'tmdp', null,
            create: $this->plan(...), filters: ['device_deploy_group' => 'device_deploy_group', 'status' => 'status'], without: ['list'], called: 'deploy_plan',
        );
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $path = self::PATH;

        return array_map($this->counted(...), [
            ...$this->assets->routes(),
            ...$this->versions->routes(),
            ...$this->groups->routes(),
            ...$this->plans->routes(),
            "GET {$path}/device_deploy_groups" => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list(
                $request, $version, "GET {$path}/device_deploy_groups", self::GROUP, ['is_default' => 'is_default', 'device_type' => ''],
                fn (array $group, array $given): bool => ! isset($given['device_type']) || in_array($given['device_type'], (array) $group['compatible_device_types'], true),
            ),
            "DELETE {$path}/device_deploy_groups/{id}" => $this->deleteGroup(...),
            "GET {$path}/deploy_plans" => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list(
                $request, $version, "GET {$path}/deploy_plans", self::PLAN, ['device_deploy_group' => 'device_deploy_group', 'status' => ''],
                fn (array $plan, array $given): bool => ! is_array($given['status'] ?? null) || in_array($plan['status'], $given['status'], true),
            ),
            "POST {$path}/device_assets/{id}/archive" => $this->change(self::ASSET, "{$path}/device_assets/{id}/archive", $this->archive(...)),
            "POST {$path}/device_assets/{id}/unarchive" => $this->change(self::ASSET, "{$path}/device_assets/{id}/unarchive", fn (Record $asset): array => ['status' => 'active']),
            "POST {$path}/device_asset_versions/{id}/archive" => $this->change(self::VERSION, "{$path}/device_asset_versions/{id}/archive", fn (Record $one): array => $one->text('status') === 'archived' ? [] : ['_before' => $one->text('status'), 'status' => 'archived']),
            "POST {$path}/device_asset_versions/{id}/unarchive" => $this->change(self::VERSION, "{$path}/device_asset_versions/{id}/unarchive", $this->unarchive(...)),
            "POST {$path}/deploy_plans/{id}/activate" => $this->change(self::PLAN, "{$path}/deploy_plans/{id}/activate", $this->activate(...)),
            "POST {$path}/deploy_plans/{id}/advance" => $this->change(self::PLAN, "{$path}/deploy_plans/{id}/advance", $this->advance(...)),
            "POST {$path}/deploy_plans/{id}/pause" => $this->change(self::PLAN, "{$path}/deploy_plans/{id}/pause", $this->pause(...)),
        ]);
    }

    /**
     * The numbers of readers are those of the moment.
     *
     * @param  Closure(RecordedRequest, ApiVersion, string, string): Response  $answer
     * @return Closure(RecordedRequest, ApiVersion, string, string): Response
     */
    private function counted(Closure $answer): Closure
    {
        return function (RecordedRequest $request, ApiVersion $version, string $id, string $other) use ($answer): Response {
            $this->counts->refresh($request->account());

            return $answer($request, $version, $id, $other);
        };
    }

    /** The version of an app that a test means, whichever account it belongs to. */
    public function named(string $id): ?Record
    {
        return $this->library->onAnyAccount(self::VERSION, $id);
    }

    /**
     * The groups that a location joins, which an update names.
     *
     * @link https://docs.stripe.com/api/terminal/locations/update
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    public function groupsOf(array $given, Record $location, RecordedRequest $request): array
    {
        if (! array_key_exists('device_deploy_groups', $given)) {
            return [];
        }
        $ids = is_array($given['device_deploy_groups']) ? array_values($given['device_deploy_groups']) : [];
        $details = [];
        foreach ($ids as $id) {
            $group = $this->find(self::GROUP, $id, $request, 'device_deploy_groups');
            foreach ($group->map('compatible_device_types') as $type) {
                if (is_string($type)) {
                    if (isset($details[$type])) {
                        throw StripeError::refusedValue("A location has one deploy group for each type of reader, and these have two for {$type}.", 'device_deploy_groups');
                    }
                    $details[$type] = $id;
                }
            }
        }

        return ['device_deploy_groups' => $ids, 'device_deploy_group_details' => $details === [] ? new stdClass : $details];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function asset(array $given): array
    {
        if (! is_array($given['android_apk'] ?? null)) {
            throw StripeError::missingParameter('android_apk');
        }

        return [...$given, 'status' => 'active'];
    }

    /**
     * "To archive an app, you must first archive all of its versions."
     *
     * @return array<string, mixed>
     */
    private function archive(Record $asset): array
    {
        foreach ($this->library->records(self::VERSION, $asset->account) as $version) {
            if ($version->text('device_asset') === $asset->id && $version->text('status') !== 'archived') {
                throw StripeError::rule("The app {$asset->id} cannot be archived before its version {$version->id} is.");
            }
        }

        return ['status' => 'archived'];
    }

    /**
     * "To unarchive an app version, you must first unarchive the app."
     *
     * @return array<string, mixed>
     */
    private function unarchive(Record $version): array
    {
        if ($this->library->record(self::ASSET, $version->text('device_asset') ?? '', $version->account)?->text('status') === 'archived') {
            throw StripeError::rule("The version {$version->id} cannot be unarchived before its app is.");
        }

        return $version->text('status') === 'archived' ? ['status' => $version->text('_before')] : [];
    }

    /**
     * The number and name of the version are in the file.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function version(array $given, RecordedRequest $request): array
    {
        $asset = $this->find(self::ASSET, $given['device_asset'] ?? null, $request, 'device_asset');
        $app = AndroidApp::read((string) $this->find('file', $given['file'] ?? null, $request, 'file')->text('_content'));
        if ($asset->text('status') === 'archived') {
            throw StripeError::rule("The app {$asset->id} is archived.");
        }
        $review = is_array($given['app_review'] ?? null) ? $given['app_review'] : [];
        unset($given['app_review']);

        return [...$given, 'android_apk' => ['app_review' => $review + ['p2pe_compliance_status' => 'unverified'], 'version_code' => $app->versionCode, 'version_name' => $app->versionName], 'status' => 'awaiting_review', 'type' => $asset->text('type')];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function review(array $given, Record $version): array
    {
        return is_array($given['app_review'] ?? null) ? Input::merge($version->values, ['android_apk' => ['app_review' => $given['app_review']]]) : $version->values;
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function group(array $given, RecordedRequest $request): array
    {
        $types = self::words($given['compatible_device_types'] ?? null);
        foreach (($given['is_default'] ?? false) === true ? $this->library->records(self::GROUP, $request->account()) : [] as $other) {
            if ($other->is('is_default') && array_intersect($types, self::words($other->values['compatible_device_types'])) !== []) { // "You can create one default deploy group per device type."
                throw StripeError::rule("{$other->id} is the default deploy group for this type of reader already.");
            }
        }

        return [
            'is_default' => false, ...$given, 'connected_devices_last_24_hours_count' => 0, 'current_device_asset_versions' => [],
            'preferred_device_assets' => ['android_apk' => ['default_launch_app' => null]], 'total_device_count' => 0,
        ];
    }

    /** "Remove all location assignments from the deploy group before deleting it." */
    private function deleteGroup(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'DELETE '.self::PATH.'/device_deploy_groups/{id}');
        $group = $this->find(self::GROUP, $id, $request, null, 404);
        foreach ($this->library->records('terminal.location', $request->account()) as $location) {
            if (in_array($id, $location->map('device_deploy_groups'), true)) {
                throw StripeError::rule("The deploy group {$id} cannot be deleted while the location {$location->id} is in it.");
            }
        }
        $this->library->forget($group);
        $gone = clone $group;
        $gone->isDeleted = true;

        return new Response(200, $gone->toArray($version));
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function plan(array $given, RecordedRequest $request): array
    {
        $group = $this->find(self::GROUP, $given['device_deploy_group'] ?? null, $request, 'device_deploy_group');
        $installed = is_array($given['device_asset_versions_to_install'] ?? null) ? array_values($given['device_asset_versions_to_install']) : [];
        $removed = is_array($given['device_assets_to_uninstall'] ?? null) ? array_values($given['device_assets_to_uninstall']) : [];
        if ($installed === [] && $removed === []) {
            throw StripeError::rule('A deploy plan needs versions to install or apps to uninstall.', null, 'parameter_missing');
        }
        foreach ($installed as $id) {
            $one = $this->find(self::VERSION, $id, $request, 'device_asset_versions_to_install');
            if ($one->text('status') !== 'approved') { // "You can deploy your app after a Stripe reviewer approves it."
                throw StripeError::rule("The version {$one->id} cannot be deployed, because its status is {$one->text('status')}.");
            }
        }
        foreach ($removed as $id) {
            $this->find(self::ASSET, $id, $request, 'device_assets_to_uninstall');
        }
        $stages = is_array($given['rollout_percentages'] ?? null) ? array_values(array_filter($given['rollout_percentages'], is_int(...))) : [100];
        $sorted = array_unique($stages);
        sort($sorted);
        if ($sorted !== $stages || end($stages) !== 100) { // "a percentage … that's greater than the previous stage's percentage, with the final stage always at 100%"
            throw StripeError::refusedValue('Every stage of a rollout has a greater percentage than the one before, and the last has 100.', 'rollout_percentages');
        }
        $config = is_array($given['mandatory_update_configuration'] ?? null) ? $given['mandatory_update_configuration'] : [];
        $type = is_string($config['type'] ?? null) ? $config['type'] : '';
        if ($type === 'deferred' && ! isset($config['deferred'])) {
            throw StripeError::missingParameter('mandatory_update_configuration[deferred]');
        }
        $none = ['applied' => 0, 'error' => 0, 'pending' => 0, 'served' => 0];

        return [
            'description' => null, 'name' => '', 'preferred_device_assets' => $group->values['preferred_device_assets'], ...$given,
            'activated_rollout_stages' => [],
            'current_rollout_stage' => self::stage($stages[0]),
            'device_asset_versions_to_install' => $installed,
            'device_assets_to_uninstall' => $removed,
            'install_deploy_statuses' => array_map(fn (mixed $id): array => ['device_asset_version' => $id, 'progress' => $none], $installed),
            'mandatory_update_configuration' => ['type' => $type, $type => $type === 'deferred' ? $config['deferred'] : new stdClass],
            'rollout_percentages' => $stages,
            'status' => 'submitted',
            'total_device_count' => 0,
            'uninstall_deploy_statuses' => array_map(fn (mixed $id): array => ['device_asset' => $id, 'progress' => $none], $removed),
        ];
    }

    /** @return list<string> */
    private static function words(mixed $given): array
    {
        return is_array($given) ? array_values(array_filter($given, is_string(...))) : [];
    }

    /** @return array<string, int> */
    private static function stage(int $percent): array
    {
        return ['connected_device_count' => 0, 'cumulative_served_device_count' => 0, 'rollout_percent' => $percent, 'served_device_count' => 0, 'started_at' => Clock::now()];
    }

    /** @return array<string, mixed> */
    private function activate(Record $plan): array
    {
        self::ensureStatus($plan, ['submitted', 'paused']);
        $this->install($plan);
        $stage = $plan->text('status') === 'paused' ? $plan->map('current_rollout_stage') : ['started_at' => Clock::now()] + $plan->map('current_rollout_stage');

        return ['status' => 'active', 'current_rollout_stage' => $stage, 'activated_rollout_stages' => $plan->map('activated_rollout_stages') === [] ? [$stage] : $plan->map('activated_rollout_stages')];
    }

    /** The group has the versions of its plan from then on. */
    private function install(Record $plan): void
    {
        $group = $this->library->record(self::GROUP, $plan->text('device_deploy_group') ?? '', $plan->account);
        if ($group === null) {
            throw StripeError::noSuch(400, 'device_deploy_group', $plan->text('device_deploy_group') ?? '', null);
        }
        $new = $plan->map('device_asset_versions_to_install');
        $assetOf = fn (mixed $id): ?string => is_string($id) ? $this->library->record(self::VERSION, $id, $plan->account)?->text('device_asset') : null;
        $replaced = [...array_map($assetOf, $new), ...$plan->map('device_assets_to_uninstall')];
        $kept = array_filter($group->map('current_device_asset_versions'), fn (mixed $id): bool => ! in_array($assetOf($id), $replaced, true));
        $group->values['current_device_asset_versions'] = [...array_values($kept), ...$new];
        $group->values['preferred_device_assets'] = $plan->values['preferred_device_assets'];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function advance(Record $plan, array $given): array
    {
        self::ensureStatus($plan, ['active']);
        $target = $given['target_rollout_percentage'] ?? null;
        $current = $plan->map('current_rollout_stage');
        if (! is_int($target) || ! in_array($target, $plan->map('rollout_percentages'), true) || $target <= $current['rollout_percent']) {
            throw StripeError::refusedValue('A deploy plan advances to a later one of its rollout_percentages.', 'target_rollout_percentage');
        }
        $stages = $plan->map('activated_rollout_stages');
        $last = array_pop($stages);
        $stage = self::stage($target);

        return ['current_rollout_stage' => $stage, 'activated_rollout_stages' => [...array_values($stages), [...(is_array($last) ? $last : $current), 'completed_at' => Clock::now()], $stage]];
    }

    /** @return array<string, mixed> */
    private function pause(Record $plan): array
    {
        self::ensureStatus($plan, ['active']);

        return ['status' => 'paused'];
    }

    /** @param  list<string>  $statuses */
    private static function ensureStatus(Record $plan, array $statuses): void
    {
        if (! in_array($plan->text('status'), $statuses, true)) {
            throw StripeError::rule("The deploy plan {$plan->id} is {$plan->text('status')}, so this is not possible.");
        }
    }

    /**
     * @param  Closure(Record, array<string, mixed>): array<string, mixed>  $change
     * @return Closure(RecordedRequest, ApiVersion, string): Response
     */
    private function change(string $kind, string $path, Closure $change): Closure
    {
        return function (RecordedRequest $request, ApiVersion $version, string $id) use ($kind, $path, $change): Response {
            $given = Input::read($request, $version, "POST {$path}");
            $record = $this->find($kind, $id, $request, null, 404);
            $record->values = [...$record->values, ...$change($record, $given)];
            $this->counts->refresh($request->account());

            return new Response(200, $record->toArray($version));
        };
    }

    private function find(string $kind, mixed $id, RecordedRequest $request, ?string $param, int $status = 400): Record
    {
        $id = is_string($id) ? $id : '';
        $name = str_replace('terminal.', '', $kind);

        return $this->library->record($kind, $id, $request->account()) ?? throw StripeError::noSuch($status, $name, $id, $param);
    }
}
