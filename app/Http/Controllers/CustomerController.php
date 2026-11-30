<?php

namespace App\Http\Controllers;

use App\Http\Requests\Customer\StoreCustomerRequest;
use App\Http\Requests\Customer\UpdateCustomerRequest;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class CustomerController extends Controller
{
    /**
     * Search customers for POS autocomplete (min 3 chars, max 10 results).
     */
    public function search(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Customer::class);

        $q = trim((string) $request->input('q', ''));

        $query = Customer::query()
            ->where('is_active', true)
            ->where(function ($sub) {
                $sub->whereNull('document')
                    ->orWhere('document', '!=', '222222222222');
            })
            ->where(function ($sub) {
                $sub->whereNull('identification_number')
                    ->orWhere('identification_number', '!=', '222222222222');
            });

        if ($q !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);

            $query->where(function ($sub) use ($escaped) {
                $sub->whereRaw("document LIKE ? ESCAPE '!'", ["%{$escaped}%"])
                    ->orWhereRaw("identification_number LIKE ? ESCAPE '!'", ["%{$escaped}%"])
                    ->orWhereRaw("name LIKE ? ESCAPE '!'", ["%{$escaped}%"])
                    ->orWhereRaw("phone LIKE ? ESCAPE '!'", ["%{$escaped}%"]);
            })->orderByRaw(
                "CASE
                    WHEN document LIKE ? ESCAPE '!' THEN 1
                    WHEN identification_number LIKE ? ESCAPE '!' THEN 2
                    WHEN name LIKE ? ESCAPE '!' THEN 3
                    ELSE 4
                END",
                ["{$escaped}%", "{$escaped}%", "{$escaped}%"]
            );
        }

        $customers = $query
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'name', 'document', 'phone', 'email', 'address', 'credit_limit'])
            ->map(function (Customer $c) {
                return [
                    'id' => $c->id,
                    'name' => $c->name,
                    'document' => $c->document,
                    'phone' => $c->phone,
                    'email' => $c->email,
                    'address' => $c->address,
                    'credit_limit' => $c->credit_limit !== null ? (float) $c->credit_limit : null,
                    'active_debt' => $c->activeDebt(),
                ];
            });

        return response()->json($customers);
    }

    /**
     * Display a listing of the customers.
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Customer::class);

        $query = Customer::withCount('sales');

        if ($search = $request->input('search')) {
            $escaped = addcslashes(trim((string) $search), '%_\\');
            $query->where(function ($q) use ($escaped) {
                $q->where('name', 'like', "%{$escaped}%")
                  ->orWhere('document', 'like', "%{$escaped}%")
                  ->orWhere('identification_number', 'like', "%{$escaped}%")
                  ->orWhere('email', 'like', "%{$escaped}%")
                  ->orWhere('phone', 'like', "%{$escaped}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('is_active', $request->boolean('status'));
        }

        $customers = $query->latest()->paginate(15)->withQueryString();

        return view('customers.index', [
            'customers' => $customers,
            'search' => $search,
            'selectedStatus' => $request->input('status'),
        ]);
    }

    /**
     * Show the form for creating a new customer.
     */
    public function create(): View
    {
        Gate::authorize('create', Customer::class);

        return view('customers.create');
    }

    /**
     * Store a newly created customer in storage.
     */
    public function store(StoreCustomerRequest $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validated();
        $business = app(\App\Services\Tenant\TenantManager::class)->get();
        if (! $request->user()->isCurrentAdmin() || ($business && $business->isRestaurant())) {
            unset($validated['credit_limit']);
        }

        $customer = Customer::create($validated);

        if ($request->wantsJson()) {
            return response()->json([
                'id' => $customer->id,
                'name' => $customer->name,
                'document' => $customer->document,
                'phone' => $customer->phone,
                'address' => $customer->address,
                'credit_limit' => $customer->credit_limit !== null ? (float) $customer->credit_limit : null,
                'active_debt' => 0.0,
                'message' => "Cliente '{$customer->name}' registrado exitosamente.",
            ], 201);
        }

        return redirect()->route('customers.index')
            ->with('status', "Cliente '{$customer->name}' registrado exitosamente.");
    }

    /**
     * Display the specified customer.
     */
    public function show(Customer $customer): View
    {
        Gate::authorize('view', $customer);

        $customer->load(['sales' => function ($q) {
            $q->latest('sale_date')->take(10);
        }]);

        $business = app(\App\Services\Tenant\TenantManager::class)->get();
        $isRetail = $business && ! $business->isRestaurant();

        $creditSummary = null;
        if ($isRetail) {
            $pendingSales = \App\Models\Sale::where('customer_id', $customer->id)
                ->where('status', 'completed')
                ->where('is_credit', true)
                ->where('balance', '>', 0)
                ->orderBy('due_date')
                ->get();

            $activeDebt = round((float) $pendingSales->sum('balance'), 2);
            $whatsappUrl = null;
            if ($pendingSales->isNotEmpty()) {
                $msg = app(\App\Services\Sales\CreditService::class)->buildWhatsAppReminderMessageForCustomer($customer, $pendingSales, $business);
                $whatsappUrl = $customer->whatsappReminderUrl($msg);
            }

            $creditSummary = [
                'active_debt' => $activeDebt,
                'pending_count' => $pendingSales->count(),
                'overdue_count' => $pendingSales->filter(fn ($s) => $s->isOverdue())->count(),
                'whatsapp_url' => $whatsappUrl,
            ];
        }

        return view('customers.show', [
            'customer' => $customer,
            'creditSummary' => $creditSummary,
        ]);
    }

    /**
     * Show the form for editing the specified customer.
     */
    public function edit(Customer $customer): View
    {
        Gate::authorize('update', $customer);

        return view('customers.edit', [
            'customer' => $customer,
        ]);
    }

    /**
     * Update the specified customer in storage.
     */
    public function update(UpdateCustomerRequest $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validated();
        $business = app(\App\Services\Tenant\TenantManager::class)->get();
        if (! $request->user()->isCurrentAdmin() || ($business && $business->isRestaurant())) {
            unset($validated['credit_limit']);
        }

        $customer->update($validated);

        return redirect()->route('customers.index')
            ->with('status', "Cliente '{$customer->name}' actualizado correctamente.");
    }

    /**
     * Remove the specified customer from storage.
     */
    public function destroy(Customer $customer): RedirectResponse
    {
        Gate::authorize('delete', $customer);

        $hasHistory = $customer->sales()->exists()
            || \App\Models\RestaurantOrder::withoutGlobalScopes()->where('customer_id', $customer->id)->exists();

        if ($hasHistory) {
            $customer->update(['is_active' => false]);

            return redirect()->route('customers.index')
                ->with('info', "El cliente '{$customer->name}' tiene ventas o pedidos registrados. Ha sido desactivado en lugar de eliminado para conservar el historial.");
        }

        $name = $customer->name;
        $customer->delete();

        return redirect()->route('customers.index')
            ->with('status', "Cliente '{$name}' eliminado correctamente.");
    }
}
