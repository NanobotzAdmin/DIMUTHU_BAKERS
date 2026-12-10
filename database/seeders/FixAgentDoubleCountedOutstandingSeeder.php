<?php

namespace Database\Seeders;

use App\Models\AdAgent;
use App\Models\AdAgentBalanceHistory;
use App\Models\StmOrderRequest;
use App\Models\StmOrderRequestHistory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * One-time fix for agent outstanding_balance that was double-counted.
 *
 * Bug: credit-agent orders were added to outstanding_balance on approval, and again on
 * dispatch confirmation (ApiGRNController::confirmOrder) when the order had been paid
 * before confirmation (payment_completed changed from 3 to 1/2). That second add wrote
 * no balance history, leaving a "jump" in the history chain equal to the order total.
 *
 * This seeder finds those unlogged jumps, matches them to an order that was
 * dispatch-confirmed inside the gap and already has an "Order Approved" balance history
 * row, then reverses the amount and logs a "Balance Correction" history row.
 *
 * Safe to run more than once: orders that already have a correction row are skipped.
 *
 * Run: php artisan db:seed --class=FixAgentDoubleCountedOutstandingSeeder
 * Dry run (no changes): set FIX_OUTSTANDING_DRY_RUN=true in .env (or the shell) first.
 */
class FixAgentDoubleCountedOutstandingSeeder extends Seeder
{
    private const TYPE = 'Balance Correction';

    public function run(): void
    {
        $dryRun = filter_var(env('FIX_OUTSTANDING_DRY_RUN', false), FILTER_VALIDATE_BOOLEAN);
        $this->info($dryRun ? 'DRY RUN - no changes will be saved.' : 'Applying corrections...');

        $totalFixed = 0;

        foreach (AdAgent::orderBy('id')->get() as $agent) {
            $orders = $this->findDoubleCountedOrders($agent);

            foreach ($orders as $order) {
                $amount = (float) $order->grand_total;

                if ($dryRun) {
                    $this->info("Agent {$agent->id} ({$agent->agent_code}): would subtract Rs. ".number_format($amount, 2)." for Order #{$order->order_number}");
                    $totalFixed++;

                    continue;
                }

                DB::transaction(function () use ($agent, $order, $amount) {
                    $locked = AdAgent::lockForUpdate()->find($agent->id);
                    $prev = (float) $locked->outstanding_balance;
                    $new = $prev - $amount;

                    $locked->outstanding_balance = $new;
                    $locked->save();

                    AdAgentBalanceHistory::create([
                        'agent_id' => $locked->id,
                        'order_id' => $order->id,
                        'previous_balance' => $prev,
                        'amount' => -$amount,
                        'new_balance' => $new,
                        'type' => self::TYPE,
                        'description' => "Correction: Order #{$order->order_number} (Rs. ".number_format($amount, 2).') was double-counted on dispatch confirmation after it was already charged on approval.',
                        'created_by' => null,
                    ]);

                    $this->info("Agent {$locked->id} ({$locked->agent_code}): Order #{$order->order_number} -Rs. ".number_format($amount, 2).' | balance '.number_format($prev, 2).' -> '.number_format($new, 2));
                });

                $totalFixed++;
            }
        }

        $this->info($totalFixed === 0
            ? 'No double-counted orders found.'
            : ($dryRun ? "{$totalFixed} correction(s) found." : "{$totalFixed} correction(s) applied."));
    }

    /**
     * Find orders of this agent whose total was added to outstanding_balance a second time.
     */
    private function findDoubleCountedOrders(AdAgent $agent): array
    {
        $history = AdAgentBalanceHistory::where('agent_id', $agent->id)->orderBy('id')->get();
        if ($history->isEmpty()) {
            return [];
        }

        $alreadyCorrected = $history->where('type', self::TYPE)->pluck('order_id')->filter()->all();
        $approvedOrderIds = $history->where('type', 'Order Approved')->pluck('order_id')->filter()->unique()->all();

        // Gaps in the history chain: [from time, to time, unlogged increase]
        $gaps = [];
        for ($i = 1; $i < $history->count(); $i++) {
            $before = $history[$i - 1];
            $after = $history[$i];
            $delta = (float) $after->previous_balance - (float) $before->new_balance;
            if ($delta > 0.01) {
                $gaps[] = [$before->created_at, $after->created_at, $delta];
            }
        }
        // Unlogged increase after the last history row
        $last = $history->last();
        $trailing = (float) $agent->outstanding_balance - (float) $last->new_balance;
        if ($trailing > 0.01) {
            $gaps[] = [$last->created_at, now(), $trailing];
        }

        $found = [];
        foreach ($gaps as [$from, $to, $delta]) {
            $confirmedIds = StmOrderRequestHistory::whereIn('order_request_id', $approvedOrderIds)
                ->where('action', 'Dispatch Confirmed')
                ->whereBetween('created_at', [$from, $to])
                ->pluck('order_request_id')
                ->unique();

            // Gap already explained by an earlier correction - nothing to do.
            $correctedInGap = StmOrderRequest::whereIn('id', $confirmedIds->intersect($alreadyCorrected))->sum('grand_total');
            if ($correctedInGap > 0 && abs((float) $correctedInGap - $delta) <= 0.01) {
                continue;
            }

            $confirmedIds = $confirmedIds->reject(fn ($id) => in_array($id, $alreadyCorrected))->all();

            if (empty($confirmedIds)) {
                continue;
            }

            $candidates = StmOrderRequest::whereIn('id', $confirmedIds)->get();

            // Only correct when the gap is exactly explained: one order, or all candidates together.
            $single = $candidates->first(fn ($o) => abs((float) $o->grand_total - $delta) <= 0.01);
            if ($single) {
                $found[] = $single;
            } elseif (abs((float) $candidates->sum('grand_total') - $delta) <= 0.01) {
                array_push($found, ...$candidates->all());
            } else {
                $this->info("Agent {$agent->id} ({$agent->agent_code}): unlogged increase of Rs. ".number_format($delta, 2)." between {$from} and {$to} does not match a confirmed order - skipped, check manually.");
            }
        }

        return $found;
    }

    private function info(string $message): void
    {
        $this->command?->info($message);
    }
}
