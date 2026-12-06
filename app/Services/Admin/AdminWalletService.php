<?php

namespace App\Services\Admin;

use App\Models\AdminWallet;
use App\Services\BaseService;
use Illuminate\Support\Facades\DB;

class AdminWalletService extends BaseService
{
    public function findOrNew(mixed $adminId): AdminWallet
    {
        // Cancellation/refund callers already own an enclosing transaction.
        // Read the current wallet under the lock, not an older RR snapshot.
        return AdminWallet::query()
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())
            ->firstOrNew(['admin_id' => $adminId]);
    }
}
