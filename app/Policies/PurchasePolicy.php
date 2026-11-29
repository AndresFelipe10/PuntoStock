<?php

namespace App\Policies;

use App\Models\Purchase;
use App\Models\User;

class PurchasePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isCurrentAdmin();
    }

    public function view(User $user, Purchase $purchase): bool
    {
        if ((int) $purchase->business_id !== (int) session('current_business_id')) {
            return false;
        }

        return $user->isCurrentAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isCurrentAdmin();
    }

    public function cancel(User $user, Purchase $purchase): bool
    {
        if ((int) $purchase->business_id !== (int) session('current_business_id')) {
            return false;
        }

        return $user->isCurrentAdmin();
    }

    public function pay(User $user, Purchase $purchase): bool
    {
        if ((int) $purchase->business_id !== (int) session('current_business_id')) {
            return false;
        }

        return $user->isCurrentAdmin();
    }

    public function cancelPayment(User $user, Purchase $purchase): bool
    {
        if ((int) $purchase->business_id !== (int) session('current_business_id')) {
            return false;
        }

        return $user->isCurrentAdmin();
    }
}
