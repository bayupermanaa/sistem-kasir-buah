<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAccountingPeriodCloseRequest;
use App\Models\AccountingPeriodClosure;
use App\Models\AccountingSetting;
use App\Services\AccountingPeriodService;
use App\Services\SingleOutletService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class AccountingPeriodController extends Controller
{
    public function __construct(
        private readonly SingleOutletService $singleOutletService,
        private readonly AccountingPeriodService $periodService,
    ) {
    }

    public function index(Request $request): View
    {
        $outlet = $this->outletFor($request);
        $setting = AccountingSetting::query()->where('outlet_id', $outlet->id)->first();
        $selectedDate = $this->parseDate($request->string('closed_through_date')->toString());
        $readiness = $this->periodService->inspectClosing($outlet, $selectedDate);
        $closures = AccountingPeriodClosure::query()
            ->with('closer:id,name')
            ->where('outlet_id', $outlet->id)
            ->latest('closed_through_date')
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        return view('accounting.period-closing', [
            'outlet' => $outlet,
            'setting' => $setting,
            'selectedDate' => $selectedDate,
            'readiness' => $readiness,
            'closures' => $closures,
        ]);
    }

    public function close(StoreAccountingPeriodCloseRequest $request): RedirectResponse
    {
        abort_unless(config('accounting.period_closing_enabled', false), 404);

        $outlet = $this->outletFor($request);
        $this->periodService->closePeriod(
            $request->user(),
            $outlet,
            $request->validated('closed_through_date')
        );

        return to_route('accounting.period-closing.index')
            ->with('success', 'Periode akuntansi berhasil ditutup.');
    }

    private function outletFor(Request $request)
    {
        $outlet = $this->singleOutletService->getDefaultOutlet();
        $user = $request->user();

        abort_unless($user?->outlet_id === null || (int) $user->outlet_id === (int) $outlet->id, 404);

        return $outlet;
    }

    private function parseDate(?string $value): string
    {
        try {
            return Carbon::parse($value ?: 'today')->toDateString();
        } catch (\Throwable) {
            return Carbon::today()->toDateString();
        }
    }
}
