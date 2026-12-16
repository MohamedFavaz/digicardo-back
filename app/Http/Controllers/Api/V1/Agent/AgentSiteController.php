<?php

namespace App\Http\Controllers\Api\V1\Agent;

use App\Http\Controllers\Controller;
use App\Models\AgentLead;
use App\Models\User;
use App\Services\AgentSiteService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The agent's own landing page (content, address, publish, images) and the leads it collects.
 * Agents: the domain is read-only here (admins set it). Franchise owners connect their own
 * domain (set, check DNS — goes live when it points at us —, remove).
 */
class AgentSiteController extends Controller
{
    use ApiResponse;

    public function __construct(protected AgentSiteService $sites) {}

    /** The `agent` middleware also admits admins and impersonation sessions; this is for real agents only. */
    private function agent(Request $request): ?User
    {
        $user = $request->user();
        // Agents and franchise owners have a landing page (franchise routes are owner-only).
        $role = $user?->role instanceof \App\Enums\UserRole ? $user->role->value : (string) $user?->role;
        if (! $user || ! in_array($role, ['agent', 'franchise'], true) || ($request->hasSession() && $request->session()->has('impersonator_agent_id'))) {
            return null;
        }

        return $user;
    }

    /** Franchise owners only (not agents, not staff, not impersonation sessions). */
    private function franchiseOwner(Request $request): ?User
    {
        $user = $this->agent($request);
        $role = $user?->role instanceof \App\Enums\UserRole ? $user->role->value : (string) $user?->role;

        return $role === 'franchise' ? $user : null;
    }

    /** PUT /franchise/site/domain — save the domain (pending until DNS is checked). */
    public function setDomain(Request $request): JsonResponse
    {
        $owner = $this->franchiseOwner($request);
        if (! $owner) {
            return $this->forbidden();
        }
        $validated = $request->validate(['domain' => 'required|string|max:253']);
        $site = $this->sites->setDomain($this->sites->forAgent($owner), $validated['domain']);

        return $this->successResponse(['site' => $this->sites->presentForOwner($site), 'dns' => $this->sites->dnsInstructions()]);
    }

    /** POST /franchise/site/domain/check — check DNS; the domain goes live when it points at us. */
    public function checkDomain(Request $request): JsonResponse
    {
        $owner = $this->franchiseOwner($request);
        if (! $owner) {
            return $this->forbidden();
        }
        $site = $this->sites->checkDomain($this->sites->forAgent($owner));

        return $this->successResponse(['site' => $this->sites->presentForOwner($site), 'dns' => $this->sites->dnsInstructions()]);
    }

    /** DELETE /franchise/site/domain */
    public function removeDomain(Request $request): JsonResponse
    {
        $owner = $this->franchiseOwner($request);
        if (! $owner) {
            return $this->forbidden();
        }
        $site = $this->sites->removeDomain($this->sites->forAgent($owner));

        return $this->successResponse(['site' => $this->sites->presentForOwner($site), 'dns' => $this->sites->dnsInstructions()]);
    }

    private function forbidden(): JsonResponse
    {
        return $this->errorResponse('AGENT_ONLY', 'Only agents and franchise owners can manage a landing page.', null, Response::HTTP_FORBIDDEN);
    }

    public function show(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        if (! $agent) {
            return $this->forbidden();
        }
        $site = $this->sites->forAgent($agent);
        $domain = $site->hasActiveDomain() ? $site->domain : null;

        return $this->successResponse([
            'site' => $this->sites->presentForOwner($site),
            // Where a franchise owner points their own domain (agents' domains are set by admins).
            'dns' => $this->sites->dnsInstructions(),
            'customers' => $this->sites->customerProfiles($agent->id)->map(fn ($p) => $this->sites->cardSummary($p, $domain))->values(),
            'unread_leads' => AgentLead::where('agent_id', $agent->id)->whereNull('read_at')->count(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        if (! $agent) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'content' => ['required', 'array'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);
        $site = $this->sites->updateContent($this->sites->forAgent($agent), $data['content'], $data['slug'] ?? null);

        return $this->successResponse(['site' => $this->sites->presentForOwner($site)]);
    }

    public function publish(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        if (! $agent) {
            return $this->forbidden();
        }
        $data = $request->validate(['published' => ['required', 'boolean']]);
        $site = $this->sites->setPublished($this->sites->forAgent($agent), (bool) $data['published']);

        return $this->successResponse(['site' => $this->sites->presentForOwner($site)]);
    }

    public function uploadImage(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        if (! $agent) {
            return $this->forbidden();
        }
        $request->validate(['image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']]);

        return $this->successResponse(['url' => $this->sites->uploadImage($agent, $request->file('image'))], [], 201);
    }

    public function leads(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        if (! $agent) {
            return $this->forbidden();
        }
        $page = AgentLead::where('agent_id', $agent->id)->latest()->paginate(max(1, min((int) $request->query('per_page', 20), 50)));

        return $this->successResponse([
            'items' => collect($page->items())->map(fn (AgentLead $l) => [
                'id' => $l->id,
                'name' => $l->name,
                'phone' => $l->phone,
                'email' => $l->email,
                'package' => $l->package,
                'message' => $l->message,
                'source_host' => $l->source_host,
                'is_read' => $l->read_at !== null,
                'created_at' => $l->created_at?->toIso8601String(),
            ])->values(),
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'unread' => AgentLead::where('agent_id', $agent->id)->whereNull('read_at')->count(),
        ]);
    }

    public function markLeadRead(Request $request, string $id): JsonResponse
    {
        $agent = $this->agent($request);
        if (! $agent) {
            return $this->forbidden();
        }
        $lead = AgentLead::where('agent_id', $agent->id)->findOrFail($id);
        $lead->update(['read_at' => $lead->read_at ?? now()]);

        return $this->successResponse(['id' => $lead->id, 'is_read' => true]);
    }

    public function destroyLead(Request $request, string $id): JsonResponse
    {
        $agent = $this->agent($request);
        if (! $agent) {
            return $this->forbidden();
        }
        AgentLead::where('agent_id', $agent->id)->findOrFail($id)->delete();

        return $this->successResponse(null);
    }
}
