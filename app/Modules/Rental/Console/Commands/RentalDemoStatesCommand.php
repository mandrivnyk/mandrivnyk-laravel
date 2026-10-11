<?php

namespace App\Modules\Rental\Console\Commands;

use App\Models\User;
use App\Modules\Rental\Demo\DemoStateFailed;
use App\Modules\Rental\Demo\DemoStates;
use App\Modules\Rental\Models\FleetUnit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * docs/tasks/P-212-nothing-to-look-at.md. Started by a person, never by the scheduler, the service provider
 * or a test base class. Without `--apply` it prints a plan and writes nothing; every state is made by the
 * real actions ({@see DemoStates}).
 */
class RentalDemoStatesCommand extends Command
{
    protected $signature = 'rental:demo-states
        {--apply : Write (or, with --rollback, remove); without it only the plan is printed}
        {--rollback : Remove the demo states and give the units their statuses back}
        {--actor= : E-mail of the existing user the events are written under (required with --apply)}';

    protected $description = 'Put the database into the states the owner-review cards ask to look at, or take them out (plan only by default)';

    public function handle(DemoStates $demo): int
    {
        $apply = (bool) $this->option('apply');
        $this->line(($apply ? 'WRITE' : 'PLAN (nothing is written)').' on database '.DB::connection()->getDatabaseName());

        return $this->option('rollback') ? $this->rollback($demo, $apply) : $this->forward($demo, $apply);
    }

    private function forward(DemoStates $demo, bool $apply): int
    {
        $plan = $demo->plan();
        $this->line('');
        $this->line('Creates its own client, its own orders and bookings. Imported rows are not read for writing.');
        foreach ($plan['steps'] as $s) {
            $this->line(sprintf('  %-20s %s', $s['card'], $s['text']));
        }
        if ($plan['blocked'] !== null) {
            $this->components->error($plan['blocked']);

            return self::FAILURE;
        }
        $this->line('');
        $this->line(sprintf('Model: legacy_id %s (id %d), dates %s .. %s. Units touched (real ones, statuses are written down and restored):',
            $plan['product']->legacy_id ?? '-', $plan['product']->id, $plan['from'], $plan['to']));
        foreach ($plan['units'] as $role => $unit) {
            $this->line(sprintf('  %-17s unit %-10s legacy_id %-6s now %s  -> %s', $role, $unit->inventory_no, $unit->legacy_id ?? '-', $unit->status->value, DemoStates::ROLES[$role]));
        }
        if (! $apply) {
            $this->line('');
            $this->line('Nothing was written. Add --apply --actor=<e-mail> to write.');

            return self::SUCCESS;
        }

        $actor = $this->actor();
        if ($actor === null) {
            return self::FAILURE;
        }
        try {
            $done = $demo->apply($actor);
        } catch (DemoStateFailed $e) {
            $this->components->error($e->getMessage());
            $this->line('Everything written so far was taken back.');

            return self::FAILURE;
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        $this->components->info("Done: {$done['orders']} orders under client #{$done['client']->id}.");

        return self::SUCCESS;
    }

    private function rollback(DemoStates $demo, bool $apply): int
    {
        $plan = $demo->rollbackPlan();
        if ($plan === null) {
            $this->line('No demo client: nothing to remove.');

            return self::SUCCESS;
        }
        $this->line("Removes {$plan['orders']} orders and {$plan['bookings']} bookings with everything under them, and the demo client.");
        $names = FleetUnit::query()->whereIn('id', array_keys($plan['units']))->pluck('inventory_no', 'id');
        foreach ($plan['units'] as $id => $was) {
            $this->line("  unit {$names[$id]} (legacy_id ".(FleetUnit::query()->whereKey($id)->value('legacy_id') ?? '-')."): status back to {$was['status']}, updated_at back to {$was['updated_at']}");
        }
        if (! $apply) {
            $this->line('Nothing was written. Add --apply to remove.');

            return self::SUCCESS;
        }
        try {
            $done = $demo->rollback();
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        $this->components->info("Removed {$done['orders']} orders, {$done['bookings']} bookings; {$done['units']} units restored.");

        return self::SUCCESS;
    }

    private function actor(): ?User
    {
        $email = (string) $this->option('actor');
        $user = $email === '' ? null : User::query()->where('email', $email)->first();
        if ($user === null) {
            $this->components->error('--actor must be the e-mail of an existing user (required with --apply).');
        }

        return $user;
    }
}
