@extends('layouts.admin')

@section('page_title', 'Sync status')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 mb-1">Supplier sync</h1>
        <p class="text-muted mb-0">Last run is read from each supplier report. Prices and supplier costs are not shown here.</p>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="stat-card"><div class="text-muted small">Not synced in 7 days</div><div class="value">{{ number_format($catalogue['stale']) }}</div></div>
    </div>
    <div class="col-md-4">
        <div class="stat-card"><div class="text-muted small">Blank supplier name</div><div class="value">{{ number_format($catalogue['blank_supplier']) }}</div></div>
    </div>
    <div class="col-md-4">
        <div class="stat-card"><div class="text-muted small">Both</div><div class="value">{{ number_format($catalogue['stale_and_blank']) }}</div></div>
    </div>
</div>

<div class="card admin-card mb-4">
    <div class="card-header bg-white fw-semibold">Suppliers</div>
    <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
            <thead>
                <tr>
                    <th>Supplier</th>
                    <th>Last run</th>
                    <th>Result</th>
                    <th>Items updated</th>
                    <th>Feed age</th>
                    <th>Stale (&gt; 7 days)</th>
                    <th>Last import-new</th>
                </tr>
            </thead>
            <tbody>
                @foreach($suppliers as $supplier)
                    <tr>
                        <td>{{ $supplier['label'] }}</td>
                        <td>{{ $supplier['last_run'] ?: '—' }}</td>
                        <td>{{ $supplier['result'] }}</td>
                        <td>{{ $supplier['updated'] === null ? '—' : number_format($supplier['updated']) }}</td>
                        <td>{{ $supplier['feed_age'] }}</td>
                        <td>{{ number_format($supplier['stale_products']) }}</td>
                        <td>{{ $supplier['import_new'] ?: '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<div class="card admin-card mb-4">
    <div class="card-header bg-white fw-semibold">Pricing checks</div>
    <div class="card-body">
        <p class="mb-3">These buttons only queue a dry run. The existing one-minute <code>schedule:run</code> cron runs it. They cannot raise or lower a price.</p>
        @if($pending['loss_check'] || $pending['reprice'])
            <p class="mb-3">Queued: {{ $pending['loss_check'] ? 'loss check' : '' }} {{ $pending['reprice'] ? 'reprice dry-run' : '' }}</p>
        @endif
        <div class="d-flex flex-wrap gap-2">
            <form method="POST" action="{{ route('admin.sync-status.loss-check') }}" onsubmit="return confirm('Queue a loss-check dry run? No prices will be changed.');">
                @csrf
                <button class="btn btn-outline-primary" type="submit">Queue loss check (dry run)</button>
            </form>
            <form method="POST" action="{{ route('admin.sync-status.reprice') }}" onsubmit="return confirm('Queue a reprice dry run? No prices will be changed.');">
                @csrf
                <button class="btn btn-outline-primary" type="submit">Queue reprice (dry run)</button>
            </form>
        </div>
    </div>
</div>

@include('admin.partials.pricing-report', ['title' => 'Latest loss check', 'report' => $lossReport])
@include('admin.partials.pricing-report', ['title' => 'Latest reprice dry run', 'report' => $repriceReport])
@endsection
