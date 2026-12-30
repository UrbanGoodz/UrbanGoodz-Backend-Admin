<?php

namespace App\Http\Controllers\Admin\UrbanGoodz;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\UrbanGoodzStrandedSafetyReport;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Lists roadside safety reports and closes them. Closing matters beyond bookkeeping: while a report is
 * open, a deleted customer's ID is kept as evidence and a community helper stays paused. Closing can
 * delete that evidence for good, so only the main administrator can do it and their id is recorded.
 */
class UrbanGoodzStrandedSafetyReportController extends Controller
{
    public function index(): View
    {
        return view('admin-views.urban-goodz.stranded.safety-reports', [
            'canClose' => $this->canClose(),
            'reports' => UrbanGoodzStrandedSafetyReport::with('request')
                ->orderByRaw('resolved_at IS NOT NULL')->latest('id')->paginate(25),
        ]);
    }

    public function close(Request $request, int $report): RedirectResponse
    {
        abort_unless($this->canClose(), 403);
        $data = $request->validate(['resolution_notes' => 'required|string|min:3|max:2000']);

        $closed = DB::transaction(function () use ($report, $data) {
            // Only an open report can be closed, so a second click cannot replace the first note.
            $closed = UrbanGoodzStrandedSafetyReport::whereKey($report)->whereNull('resolved_at')
                ->update(['resolved_at' => now(), 'resolution_notes' => $data['resolution_notes']]);
            if ($closed) {
                DB::table('urban_goodz_activity_logs')->insert([
                    'loggable_type' => UrbanGoodzStrandedSafetyReport::class, 'loggable_id' => $report, 'event' => 'safety_report_closed',
                    'description' => 'Roadside safety report closed', 'causer_type' => Admin::class, 'causer_id' => auth('admin')->id(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $closed;
        });

        $closed ? Toastr::success('Safety report closed.') : Toastr::warning('That report is already closed.');

        return back();
    }

    private function canClose(): bool
    {
        return (int) auth('admin')->user()?->role_id === 1;
    }
}
