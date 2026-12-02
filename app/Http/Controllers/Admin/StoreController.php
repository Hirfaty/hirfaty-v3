<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\AdminStoreListService;
use App\Services\SpreadsheetExportService;
use App\Services\StoreVerificationService;
use App\Services\TextTranslationService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class StoreController extends Controller
{
    public function __construct(private StoreVerificationService $verification) {}

    public function index(Request $request, AdminStoreListService $list, TextTranslationService $translations)
    {
        $search = $request->string('search')->trim()->value() ?: null;
        $status = $request->input('status') ?: null;
        $categoryId = $request->integer('category_id') ?: null;

        $query = $list->query(['search' => $search, 'status' => $status, 'category_id' => $categoryId])
            ->with(['user', 'category', 'city'])
            ->withCount('products');

        // Oldest submission first: a review queue worked newest-first leaves
        // the earliest applicant waiting longest.
        $stores = $query
            ->orderByRaw('CASE WHEN verification_status = ? THEN 0 ELSE 1 END', [Store::VERIFICATION_PENDING])
            ->orderByRaw('COALESCE(submitted_at, created_at) ASC')
            ->paginate(20)
            ->withQueryString();

        // Counts ignore the active status filter — otherwise every tab but the
        // selected one reads 0 — while still respecting the search and category.
        $counts = $list->query(['search' => $search, 'category_id' => $categoryId])
            ->selectRaw('verification_status, count(*) as count')
            ->groupBy('verification_status')
            ->pluck('count', 'verification_status');

        return Inertia::render('admin/stores/index', [
            'stores' => $stores->through(fn (Store $store) => [
                'id' => $store->id,
                'store_name' => $store->store_name,
                'slug' => $store->slug,
                'type' => $store->type,
                'logo' => $store->logo,
                'description' => $store->description,
                'is_translating' => $store->is_translating,
                // Null while there is nothing to translate (not approved, or no text).
                'is_translated' => $store->wantsTranslation() ? $translations->isCurrent($store) : null,
                'verification_status' => $store->verification_status,
                'rejection_reason' => $store->rejection_reason,
                'submitted_at' => $store->submitted_at?->toIso8601String(),
                'approved_at' => $store->approved_at?->toIso8601String(),
                'created_at' => $store->created_at?->toIso8601String(),
                'products_count' => $store->products_count,
                // The exact fields the seller still owes us, so an admin can
                // see why a shop is not reviewable without opening it.
                'missing_fields' => $store->missingProfileFields(),
                'category' => $store->category?->translated_name,
                'city' => $store->city?->name,
                'owner' => $store->user === null ? null : [
                    'id' => $store->user->id,
                    'name' => trim("{$store->user->first_name} {$store->user->last_name}"),
                    'email' => $store->user->email,
                ],
            ]),
            'filters' => [
                'search' => $search ?? '',
                'status' => $status ?? '',
                'category_id' => $categoryId ?? '',
            ],
            'categories' => $list->categoryOptions(),
            'statusCounts' => $counts,
            'statuses' => Store::VERIFICATION_STATUSES,
        ]);
    }

    /**
     * Download the workshops the admin is looking at — every page, under the
     * current search, status tab and category — as CSV or Excel.
     */
    public function export(Request $request, AdminStoreListService $list)
    {
        $data = $request->validate([
            'format' => ['required', Rule::in(SpreadsheetExportService::FORMATS)],
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(Store::VERIFICATION_STATUSES)],
            'category_id' => ['nullable', 'integer'],
        ]);

        return $list->export($data['format'], $data);
    }

    /** "Retraduire": queue the shop presentation's translation again. */
    public function translate(Store $store, TextTranslationService $translations)
    {
        return $translations->queue($store)
            ? back()->with('success', 'Traduction lancée en arrière-plan.')
            : back()->with('error', 'Rien à traduire, ou aucune clé Claude n’est configurée.');
    }

    public function approve(Request $request, Store $store)
    {
        /*
         * Refuse to approve a shop that is still missing required fields.
         * The button is hidden for these in the UI, but the endpoint is the
         * boundary — approving an empty shop would put a blank storefront in
         * front of buyers.
         */
        if (! $store->hasCompleteProfile()) {
            return back()->with('error', "« {$store->store_name} » n'a pas encore rempli toutes ses informations.");
        }

        $this->verification->approve($store, $request->user());

        return back()->with('success', "Atelier « {$store->store_name} » validé.");
    }

    public function reject(Request $request, Store $store)
    {
        $data = $request->validate([
            // Required and substantive: the reason is mailed to the seller as
            // their only instruction on what to fix.
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $this->verification->reject($store, $request->user(), $data['reason']);

        return back()->with('success', "Atelier « {$store->store_name} » refusé. Le vendeur a été prévenu.");
    }
}
