<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompleteTransactionRefundRequest;
use App\Http\Requests\VoidTransactionRequest;
use App\Models\Transaction;
use App\Services\SingleOutletService;
use App\Services\TransactionRefundService;
use App\Services\TransactionVoidService;
use Illuminate\Http\RedirectResponse;

class TransactionVoidController extends Controller
{
    public function __construct(
        private readonly SingleOutletService $singleOutletService,
        private readonly TransactionVoidService $voidService,
        private readonly TransactionRefundService $refundService,
    ) {
    }

    public function store(VoidTransactionRequest $request, int $transaction): RedirectResponse
    {
        $transaction = Transaction::query()->findOrFail($transaction);
        $this->assertOwnerTransaction($request->user(), $transaction);

        $this->voidService->void(
            $request->user(),
            $transaction,
            $request->string('reason')->toString(),
            $request->string('idempotency_key')->toString(),
        );

        return back()->with('success', 'Transaksi berhasil dibatalkan. Refund tetap menunggu konfirmasi terpisah.');
    }

    public function completeRefund(CompleteTransactionRefundRequest $request, int $transaction): RedirectResponse
    {
        $transaction = Transaction::query()->findOrFail($transaction);
        $this->assertOwnerTransaction($request->user(), $transaction);

        $this->refundService->complete(
            $request->user(),
            $transaction,
            $request->string('method')->toString(),
            $request->input('external_reference'),
            $request->input('notes'),
        );

        return back()->with('success', 'Refund berhasil dikonfirmasi.');
    }

    private function assertOwnerTransaction($user, Transaction $transaction): void
    {
        abort_unless($user?->role === 'owner', 403);
        abort_unless((int) $transaction->outlet_id === $this->singleOutletService->getDefaultOutletId(), 403);
    }
}
