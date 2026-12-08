<?php

namespace App\Http\Controllers\Api\V1\Franchise;

use App\Http\Controllers\Controller;
use App\Models\FranchiseStaffPayment;
use App\Models\User;
use App\Services\FranchiseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Franchise dashboard, staff management (owner) and commission payouts. */
class FranchiseStaffController extends Controller
{
    public function __construct(private readonly FranchiseService $franchises)
    {
    }

    private function owner(Request $request): User
    {
        return $request->attributes->get('franchise_owner');
    }

    /** Charts for the Analytics page (owner: whole franchise; staff: own cards). ?days=7|30|90|365 */
    public function analytics(Request $request, \App\Services\FranchiseAnalyticsService $analytics): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $analytics->overview($this->owner($request), $request->user(), (int) $request->query('days', 30))]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->franchises->dashboard($this->owner($request), $request->user())]);
    }

    // ── Staff (owner only) ──

    public function index(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->franchises->staffSummaries($this->owner($request))]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $validated = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->whereNull('deleted_at')],
            'mobile' => ['nullable', 'string', 'min:10', 'max:20', Rule::unique('users', 'mobile')->whereNull('deleted_at')],
            'password' => 'required|string|min:8',
            'commission_type' => 'required|string|in:fixed,percentage',
            'commission_value' => 'required|numeric|min:0|max:100000',
        ]);
        if ($validated['commission_type'] === 'percentage' && $validated['commission_value'] > 100) {
            return $this->invalid('commission_value', 'A percentage commission cannot be more than 100.');
        }

        $staff = $this->franchises->createStaff($this->owner($request), $validated);

        return response()->json(['success' => true, 'data' => $staff, 'message' => 'Staff member added.'], Response::HTTP_CREATED);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $staff = $this->franchises->findStaff($this->owner($request), $id);
        if ($request->has('email')) {
            $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        }
        $validated = $request->validate([
            'name' => 'sometimes|string|min:2|max:100',
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($staff->id)->whereNull('deleted_at')],
            'mobile' => ['nullable', 'string', 'min:10', 'max:20', Rule::unique('users', 'mobile')->ignore($staff->id)->whereNull('deleted_at')],
            'password' => 'nullable|string|min:8',
            'status' => 'sometimes|string|in:active,suspended',
            'commission_type' => 'sometimes|string|in:fixed,percentage',
            'commission_value' => 'sometimes|numeric|min:0|max:100000',
        ]);
        $type = $validated['commission_type'] ?? $staff->staffSettings?->commission_type;
        if ($type === 'percentage' && ($validated['commission_value'] ?? $staff->staffSettings?->commission_value ?? 0) > 100) {
            return $this->invalid('commission_value', 'A percentage commission cannot be more than 100.');
        }

        $staff = $this->franchises->updateStaff($staff, $validated);

        return response()->json(['success' => true, 'data' => $staff, 'message' => 'Staff member updated.']);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->franchises->deleteStaff($this->franchises->findStaff($this->owner($request), $id));

        return response()->json(['success' => true, 'message' => 'Staff member removed. Their cards stay in the franchise.']);
    }

    /** Owner: open a staff member's panel ("Impersonate"). */
    public function impersonate(Request $request, string $id): JsonResponse
    {
        $staff = $this->franchises->findStaff($this->owner($request), $id);
        $this->franchises->impersonateStaff($this->owner($request), $staff);

        return response()->json(['success' => true, 'data' => ['redirect_url' => '/franchise/dashboard'], 'message' => "Viewing {$staff->name}'s panel."]);
    }

    // ── Cash handovers (staff → owner) ──

    /** Owner: all (?status=pending&staff_id=); staff: their own. */
    public function handovers(Request $request, \App\Services\FranchiseCashService $cash): JsonResponse
    {
        $page = $cash->list($this->owner($request), $request->user(), $request->query('status'), $request->query('staff_id'));

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'pending' => $cash->pendingCount($this->owner($request))],
        ]);
    }

    /** Staff: "I handed over ₹X" (pending). Owner: money received from staff_id (confirmed). */
    public function recordHandover(Request $request, \App\Services\FranchiseCashService $cash): JsonResponse
    {
        $owner = $this->owner($request);
        $isOwner = FranchiseService::isOwner($request->user());
        $data = $request->validate([
            'amount' => 'required|numeric|min:1|max:1000000',
            'method' => 'nullable|string|max:40',
            'note' => 'nullable|string|max:255',
            'handed_on' => 'nullable|date|before_or_equal:today',
            'staff_id' => $isOwner ? 'required|string|size:26' : 'prohibited',
        ]);
        $staff = $isOwner ? $this->franchises->findStaff($owner, $data['staff_id'], true) : $request->user();
        $handover = $cash->record($owner, $request->user(), $staff, $data);

        return response()->json(['success' => true, 'data' => $handover, 'message' => $isOwner ? 'Money received recorded.' : 'Sent to your franchise owner to confirm.'], Response::HTTP_CREATED);
    }

    public function confirmHandover(Request $request, string $id, \App\Services\FranchiseCashService $cash): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $cash->decide($this->owner($request), $id, true), 'message' => 'Confirmed.']);
    }

    public function rejectHandover(Request $request, string $id, \App\Services\FranchiseCashService $cash): JsonResponse
    {
        $data = $request->validate(['reason' => 'nullable|string|max:255']);

        return response()->json(['success' => true, 'data' => $cash->decide($this->owner($request), $id, false, $data['reason'] ?? null), 'message' => 'Rejected.']);
    }

    public function deleteHandover(Request $request, string $id, \App\Services\FranchiseCashService $cash): JsonResponse
    {
        $cash->delete($this->owner($request), $request->user(), $id);

        return response()->json(['success' => true, 'message' => 'Removed.']);
    }

    // ── Payouts ──

    /** Owner: all payouts (optionally one staff member). Staff: their own payouts. */
    public function payments(Request $request): JsonResponse
    {
        $staffId = FranchiseService::isOwner($request->user()) ? $request->query('staff_id') : $request->user()->id;
        $page = $this->franchises->listPayments($this->owner($request), $staffId);

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function recordPayment(Request $request, string $id): JsonResponse
    {
        $staff = $this->franchises->findStaff($this->owner($request), $id, true);
        $validated = $request->validate([
            'amount' => 'required|numeric|min:1|max:1000000',
            'method' => 'nullable|string|max:40',
            'note' => 'nullable|string|max:255',
            'paid_on' => 'nullable|date|before_or_equal:today',
        ]);

        $payment = $this->franchises->recordPayment($this->owner($request), $staff, $validated);

        return response()->json(['success' => true, 'data' => $payment, 'message' => 'Payment recorded.'], Response::HTTP_CREATED);
    }

    public function deletePayment(Request $request, string $paymentId): JsonResponse
    {
        FranchiseStaffPayment::where('franchise_id', $this->owner($request)->id)->findOrFail($paymentId)->delete();

        return response()->json(['success' => true, 'message' => 'Payment removed.']);
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['success' => false, 'error' => [
            'code' => 'VALIDATION_ERROR',
            'message' => $message,
            'details' => [$field => [$message]],
        ]], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
