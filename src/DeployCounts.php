<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * How many readers are in a deploy group, and how many of them have installed an app.
 *
 * A reader of the fake that is online installs an update at once. This follows the documentation, because test mode has no apps.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/terminal/deploy_plans/object
 */
final readonly class DeployCounts
{
    public function __construct(private Library $library) {}

    public function refresh(?string $account): void
    {
        foreach ($this->library->records('terminal.device_deploy_group', $account) as $group) {
            $group->values['total_device_count'] = count($this->readers($group));
            $group->values['connected_devices_last_24_hours_count'] = count(array_filter($this->readers($group), self::isOnline(...)));
        }
        foreach ($this->library->records('terminal.deploy_plan', $account) as $plan) {
            $group = $this->library->record('terminal.device_deploy_group', (string) $plan->text('device_deploy_group'), $account);
            if ($plan->text('status') === 'active' && $group !== null) {
                $this->count($plan, $this->readers($group));
            }
        }
    }

    /** @param  list<Record>  $readers */
    private function count(Record $plan, array $readers): void
    {
        $online = count(array_filter($readers, self::isOnline(...)));
        $stage = $plan->map('current_rollout_stage');
        $percent = is_int($stage['rollout_percent'] ?? null) ? $stage['rollout_percent'] : 100;
        // What was installed once stays, also when a reader is offline later.
        $before = $plan->number('_installed');
        $installed = min(count($readers), max($before, min($online, (int) ceil(count($readers) * $percent / 100))));
        $plan->values['_installed'] = $installed;
        $progress = ['applied' => $installed, 'error' => 0, 'pending' => count($readers) - $installed, 'served' => 0];
        $plan->values['total_device_count'] = count($readers);
        foreach (['install_deploy_statuses', 'uninstall_deploy_statuses'] as $list) {
            $plan->values[$list] = array_map(fn (mixed $one): array => ['progress' => $progress] + (is_array($one) ? $one : []), array_values($plan->map($list)));
        }
        // "For non-progressive plans, [...] device counts default to 0."
        if (count($plan->map('rollout_percentages')) < 2) {
            return;
        }
        $stages = array_values(array_filter($plan->map('activated_rollout_stages'), is_array(...)));
        $earlier = $stages[count($stages) - 2]['cumulative_served_device_count'] ?? 0;
        $counted = ['connected_device_count' => $online, 'cumulative_served_device_count' => $installed, 'served_device_count' => $installed - (is_int($earlier) ? $earlier : 0)] + $stage;
        array_pop($stages);
        $plan->values['current_rollout_stage'] = $counted;
        $plan->values['activated_rollout_stages'] = [...$stages, $counted];
    }

    /** @return list<Record> The readers at the locations of a group. The default group has those whose location names no other. */
    private function readers(Record $group): array
    {
        $types = $group->map('compatible_device_types');
        $found = [];
        foreach ($this->library->records('terminal.reader', $group->account) as $reader) {
            $type = str_replace('simulated_', '', (string) $reader->text('device_type'));
            $type = $type === 'wisepos_e' ? 'bbpos_wisepos_e' : $type;
            $named = $this->library->record('terminal.location', (string) $reader->text('location'), $group->account)?->map('device_deploy_group_details')[$type] ?? null;
            if (! $reader->isDeleted && in_array($type, $types, true) && ($named === $group->id || ($named === null && $group->is('is_default')))) {
                $found[] = $reader;
            }
        }

        return $found;
    }

    private static function isOnline(Record $reader): bool
    {
        return $reader->text('status') === 'online';
    }
}
