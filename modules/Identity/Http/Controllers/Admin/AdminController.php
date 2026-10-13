<?php

declare(strict_types=1);

namespace ModulesShoppingComplex\Identity\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use ModulesShoppingComplex\Analytics\Services\AdminAnalyticsService;
use ModulesShoppingComplex\Analytics\Services\GrowthAnalyticsService;
use ModulesShoppingComplex\Identity\Http\Requests\Admin\AdminDashboardRequest;
use ModulesShoppingComplex\Identity\Http\Requests\Admin\SendAdminInviteRequest;
use ModulesShoppingComplex\Identity\Http\Requests\Admin\SendVendorReminderRequest;
use ModulesShoppingComplex\Identity\Models\User;
use ModulesShoppingComplex\Identity\Models\VendorOnboarding;
use ModulesShoppingComplex\Identity\Services\Auth\AuthService;
use ModulesShoppingComplex\Identity\Services\VendorOnboardingService;
use ModulesShoppingComplex\Identity\Services\VendorReminderService;
use ModulesShoppingComplex\Shared\Pagination\PageSize;
use ModulesShoppingComplex\Shared\Support\ReportPeriods;

class AdminController extends Controller
{
    private const MAX_PER_PAGE = 100;

    public function __construct(
        private readonly AdminAnalyticsService $adminAnalyticsService,
        private readonly GrowthAnalyticsService $growthAnalyticsService,
        private readonly VendorOnboardingService $onboardingService,
        private readonly VendorReminderService $reminderService,
        private readonly AuthService $authService,
    ) {}

    public function stats(AdminDashboardRequest $request): Response|JsonResponse
    {
        $from = $request->from();
        $to = $request->to();

        $data = [
            ...$this->adminAnalyticsService->getPlatformStats(),
            'botStats' => $this->adminAnalyticsService->getPlatformBotStats($from, $to->addDay()),
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'today' => ReportPeriods::today()->toDateString(),
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('Admin/Dashboard', $data);
    }

    public function growth(Request $request): Response|JsonResponse
    {
        $data = $this->growthAnalyticsService->getGrowthMetrics((string) $request->query('granularity', 'week'));

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('Admin/Growth', $data);
    }

    public function settings(): Response
    {
        return Inertia::render('Admin/Settings');
    }

    public function botMonitor(Request $request): Response|JsonResponse
    {
        $perPage = PageSize::resolve($request->get('per_page'), 50, self::MAX_PER_PAGE);
        $data = ['interactions' => $this->adminAnalyticsService->getRecentInteractions($perPage)];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('Admin/BotMonitor', $data);
    }

    public function users(Request $request): Response|JsonResponse
    {
        $filters = $request->only(['role', 'search', 'per_page']);
        $data = [
            'users' => $this->adminAnalyticsService->getUserList($filters),
            'summary' => $this->adminAnalyticsService->getPlatformStats(),
            'filters' => [
                'role' => (string) $request->get('role', ''),
                'search' => trim((string) $request->get('search', '')),
            ],
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('Admin/Users', $data);
    }

    public function subscriptions(Request $request): Response|JsonResponse
    {
        $filters = $request->only(['method', 'per_page']);
        $data = [
            'payments' => $this->adminAnalyticsService->getPaidCoinPurchases($filters),
            'stellarNetwork' => (string) config('services.stellar.network', 'testnet'),
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('Admin/Subscriptions', $data);
    }

    public function updateUser(Request $request, User $user): JsonResponse
    {
        if ($user->id === Auth::id()) {
            return response()->json(['message' => 'You cannot change your own role.'], 422);
        }

        $validated = $request->validate([
            'role' => 'required|in:admin,customer,vendor',
        ]);

        $user->update($validated);
        $user->refresh();

        Log::info('Admin changed user role', [
            'target_user_id' => $user->id,
            'new_role' => $user->role,
            'changed_by' => Auth::id(),
        ]);

        return response()->json([
            'message' => 'User updated successfully.',
            'user' => $user,
        ]);
    }

    public function inviteAdmin(SendAdminInviteRequest $request): RedirectResponse
    {
        $email = $request->validated('email');
        $previousRole = User::where('email', $email)->value('role');

        $invitee = $this->authService->inviteAdmin(
            name: $request->validated('name'),
            email: $email,
            invitedBy: (string) Auth::user()?->name,
        );

        Log::info('Admin invited a new administrator', [
            'invited_user_id' => $invitee->id,
            'invited_by' => Auth::id(),
            'previous_role' => $previousRole,
        ]);

        return back()->with('success', $previousRole === null
            ? "Invitation sent to {$invitee->email}."
            : "{$invitee->name} was promoted from {$previousRole} to admin — an invitation was sent to {$invitee->email}. Their {$previousRole} access has been replaced.");
    }

    public function viewVendorDocument(User $user, string $field): HttpResponse|RedirectResponse
    {
        $allowed = ['certificate_of_incorporation', 'government_issued_id', 'proof_of_address'];
        abort_if(! in_array($field, $allowed, true), 404);

        $onboarding = VendorOnboarding::where('user_id', $user->id)->firstOrFail();
        $path = $onboarding->$field;

        abort_if(! $path, 404);

        abort_if(! Storage::disk('local')->exists($path), 404);

        $mimeType = mime_content_type(Storage::disk('local')->path($path)) ?: 'application/octet-stream';

        return response(Storage::disk('local')->get($path), 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="'.basename($path).'"',
        ]);
    }

    public function pendingVendors(Request $request): Response|JsonResponse
    {
        $perPage = PageSize::resolve($request->get('per_page'), max: self::MAX_PER_PAGE);
        $status = (string) $request->get('status', 'pending_review');
        $search = trim((string) $request->get('search', ''));

        $vendors = $status === 'all'
            ? $this->adminAnalyticsService->getAllVendors($perPage, $search)
            : $this->adminAnalyticsService->getPendingVendors($perPage, $status);

        $data = [
            'vendors' => $vendors,
            'activeStatus' => $status,
            'search' => $search,
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('Admin/Vendors', $data);
    }

    public function referralParticipants(Request $request): Response|JsonResponse
    {
        $data = [
            ...$this->adminAnalyticsService->getCampaignParticipants($request->only(['search', 'per_page'])),
            'search' => trim((string) $request->get('search', '')),
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('Admin/ReferralParticipants', $data);
    }

    public function referralParticipant(User $user): JsonResponse
    {
        abort_if($user->role !== 'vendor', 404);

        return response()->json($this->adminAnalyticsService->getCampaignParticipant($user));
    }

    public function approveVendor(User $user): RedirectResponse
    {
        try {
            $this->onboardingService->approveOnboarding($user, Auth::user());
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        Log::info('Vendor application approved', [
            'vendor_id' => $user->id,
            'approved_by' => Auth::id(),
        ]);

        return back()->with('success', 'Vendor approved successfully.');
    }

    public function sendReminders(SendVendorReminderRequest $request): RedirectResponse
    {
        $data = $request->validated();

        if ($request->hasFile('banner')) {
            $path = $request->file('banner')->store('campaign-banners', 'public');
            $data['banner_url'] = Storage::disk('public')->url($path);
        }

        $count = $this->reminderService->queueReminders($data);

        Log::info('Admin queued vendor reminders', [
            'queued_for' => $count,
            'target' => $request->validated('target'),
            'queued_by' => Auth::id(),
        ]);

        if ($count === 0) {
            return back()->with('error', 'No vendors matched — nothing was sent.');
        }

        return back()->with('success', "Reminder queued for {$count} vendor".($count === 1 ? '' : 's').'.');
    }

    public function rejectVendor(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:500',
        ]);

        try {
            $this->onboardingService->rejectOnboarding($user, Auth::user(), $validated['rejection_reason']);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        Log::info('Vendor application rejected', [
            'vendor_id' => $user->id,
            'rejected_by' => Auth::id(),
            'reason' => $validated['rejection_reason'],
        ]);

        return back()->with('success', 'Vendor rejected successfully.');
    }
}
