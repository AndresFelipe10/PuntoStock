<?php

namespace App\Policies;

use App\Models\SaleReturn;
use App\Models\User;

class SaleReturnPolicy
{
    public function view(User $user, SaleReturn $saleReturn): bool
    {
        if ((int) $saleReturn->business_id !== (int) session('current_business_id')) {
            return false;
        }

        return $user->isCurrentAdmin() || $user->isCurrentEmployee();
    }

    public function create(User $user): bool
    {
        return $user->isCurrentAdmin();
    }
}
