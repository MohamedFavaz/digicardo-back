<?php

namespace App\Services;

use App\Models\FranchiseCashHandover;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Cash handovers: staff collect money from customers, keep their commission and hand the rest to
 * the franchise owner. Staff record a handover (pending); the owner confirms or rejects it.
 *
 * Per staff member (see FranchiseService::staffSummaries):
 *   cash_due = collected − commission − confirmed handovers + commission the owner paid out
 *   > 0: the staff member still holds franchise money; < 0: the franchise owes them commission.
 */
class FranchiseCashService
{
    /** Staff: "I handed over ₹X". Owner (with a staff member): money received — confirmed at once. */
    public function record(User $owner, User $actor, User $staff, array $data): FranchiseCashHandover
    {
        $byOwner = FranchiseService::isOwner($actor);

        return FranchiseCashHandover::create([
            'franchise_id' => $owner->id,
            'staff_id' => $staff->id,
            'amount' => round((float) $data['amount'], 2),
            'method' => $data['method'] ?? null,
            'note' => $data['note'] ?? null,
            'handed_on' => $data['handed_on'] ?? now()->toDateString(),
            'status' => $byOwner ? FranchiseCashHandover::CONFIRMED : FranchiseCashHandover::PENDING,
            'decided_at' => $byOwner ? now() : null,
        ]);
    }

    /** Owner: list (all staff, or one); staff: their own. */
    public function list(User $owner, User $actor, ?string $status = null, ?string $staffId = null): LengthAwarePaginator
    {
        $query = FranchiseCashHandover::where('franchise_id', $owner->id)
            ->with(['staff' => fn ($q) => $q->withTrashed()->select('id', 'name')]);
        if (! FranchiseService::isOwner($actor)) {
            $query->where('staff_id', $actor->id);
        } elseif ($staffId) {
            $query->where('staff_id', $staffId);
        }
        if ($status && in_array($status, [FranchiseCashHandover::PENDING, FranchiseCashHandover::CONFIRMED, FranchiseCashHandover::REJECTED], true)) {
            $query->where('status', $status);
        }

        return $query->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('handed_on')->orderByDesc('created_at')->paginate(25);
    }

    public function pendingCount(User $owner): int
    {
        return FranchiseCashHandover::where('franchise_id', $owner->id)->where('status', FranchiseCashHandover::PENDING)->count();
    }

    /** Owner confirms (money received) or rejects (not received) a pending handover. */
    public function decide(User $owner, string $id, bool $confirm, ?string $reason = null): FranchiseCashHandover
    {
        $handover = FranchiseCashHandover::where('franchise_id', $owner->id)->findOrFail($id);
        if ($handover->status !== FranchiseCashHandover::PENDING) {
            throw ValidationException::withMessages(['handover' => ['This handover has already been '.$handover->status.'.']]);
        }
        $handover->forceFill([
            'status' => $confirm ? FranchiseCashHandover::CONFIRMED : FranchiseCashHandover::REJECTED,
            'reject_reason' => $confirm ? null : ($reason ?: null),
            'decided_at' => now(),
        ])->save();

        return $handover->fresh('staff');
    }

    /** Staff may withdraw their own pending entry; the owner may remove any entry (mistakes). */
    public function delete(User $owner, User $actor, string $id): void
    {
        $handover = FranchiseCashHandover::where('franchise_id', $owner->id)->findOrFail($id);
        if (! FranchiseService::isOwner($actor) && ($handover->staff_id !== $actor->id || $handover->status !== FranchiseCashHandover::PENDING)) {
            throw new AccessDeniedHttpException('Only pending entries you made can be removed.');
        }
        $handover->delete();
    }

    /** Confirmed and pending totals per staff member: [staff_id => ['confirmed' => x, 'pending' => y]]. */
    public function totalsByStaff(User $owner): array
    {
        $rows = FranchiseCashHandover::where('franchise_id', $owner->id)
            ->whereIn('status', [FranchiseCashHandover::CONFIRMED, FranchiseCashHandover::PENDING])
            ->selectRaw('staff_id, status, COALESCE(SUM(amount), 0) as total')
            ->groupBy('staff_id', 'status')
            ->get();
        $out = [];
        foreach ($rows as $r) {
            $out[$r->staff_id][$r->status] = (float) $r->total;
        }

        return $out;
    }
}
