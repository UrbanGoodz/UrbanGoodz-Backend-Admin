@extends('layouts.admin.app')
@section('title', 'Stranded — Safety reports')

@section('content')
<div class="container-fluid">
  <div class="page-header">
    <h1 class="page-header-title">Stranded &mdash; Safety reports
      <a href="{{ route('admin.urban-goodz.stranded.live') }}" class="btn btn-sm btn-outline-primary ml-2">Live operations</a>
    </h1>
    <p class="text-muted mb-0">Close a report once you have dealt with it. While it is open, a reported community helper stays paused, and if either person deletes their account their ID is kept. After closing, that ID is deleted within about an hour, unless another report is open.</p>
  </div>

  <div class="card">
    <div class="table-responsive">
      <table class="table mb-0">
        <thead class="thead-light"><tr><th>Report</th><th>Request</th><th>Filed by</th><th>Reason</th><th>Status</th></tr></thead>
        <tbody>
        @forelse ($reports as $report)
          <tr>
            <td>#{{ $report->id }}<br><small class="text-muted">{{ $report->created_at?->format('M j, Y g:i A') }}</small></td>
            <td>{{ $report->request?->request_number ?? '#'.$report->request_id }}</td>
            <td>{{ $report->reporter_role === 'responder' ? 'Helper' : 'Customer' }} #{{ $report->reporter_user_id }}</td>
            <td style="white-space:normal;min-width:240px">
              <strong>{{ ucfirst(str_replace('_', ' ', $report->reason_code)) }}</strong>
              @if ($report->details)<div>{{ $report->details }}</div>@endif
            </td>
            <td style="white-space:normal;min-width:260px">
              @if ($report->resolved_at)
                <span class="badge badge-soft-success">Closed {{ $report->resolved_at->format('M j, Y') }}</span>
                <div class="text-muted">{{ $report->resolution_notes }}</div>
              @elseif (! $canClose)
                <span class="badge badge-soft-warning">Open</span>
                <div class="text-muted">Only the main administrator can close reports.</div>
              @else
                <form method="POST" action="{{ route('admin.urban-goodz.stranded.safety-reports.close', $report->id) }}">
                  @csrf
                  <label class="sr-only" for="note-{{ $report->id }}">What was decided</label>
                  <textarea id="note-{{ $report->id }}" name="resolution_notes" class="form-control mb-2" rows="2" minlength="3" maxlength="2000" required placeholder="What was decided"></textarea>
                  <button class="btn btn-sm btn--primary">Close report</button>
                </form>
              @endif
            </td>
          </tr>
        @empty
          <tr><td colspan="5" class="text-center py-4 text-muted">No safety reports yet.</td></tr>
        @endforelse
        </tbody>
      </table>
    </div>
  </div>
  <div class="mt-3">{{ $reports->links() }}</div>
</div>
@endsection
