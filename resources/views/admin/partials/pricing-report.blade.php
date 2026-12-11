<div class="card admin-card mb-4">
    <div class="card-header bg-white fw-semibold">{{ $title }}</div>
    <div class="card-body">
        @if(empty($report['path']))
            <p class="text-muted mb-0">No report yet.</p>
        @else
            <p class="mb-2"><code>{{ $report['path'] }}</code></p>
            <p class="mb-3">
                @foreach($report['counts'] as $reason => $count)
                    <span class="me-3">{{ $reason }}: {{ number_format($count) }}</span>
                @endforeach
            </p>
            @if($report['rows'] === [])
                <p class="text-muted mb-0">No priced rows to preview.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>SKU</th>
                                <th>Old</th>
                                <th>New</th>
                                <th>Floor</th>
                                <th>Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($report['rows'] as $row)
                                <tr>
                                    <td>{{ $row['sku'] ?? '' }}</td>
                                    <td>{{ $row['old'] ?? '' }}</td>
                                    <td>{{ $row['new'] ?? '' }}</td>
                                    <td>{{ $row['floor'] ?? '' }}</td>
                                    <td>{{ $row['reason'] ?? '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </div>
</div>
