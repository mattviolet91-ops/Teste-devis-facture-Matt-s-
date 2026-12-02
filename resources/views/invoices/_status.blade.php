@php
    $invoiceBadge = match (true) {
        $invoice->isCredit() => 'badge-warning',
        $invoice->isOverdue() => 'badge-danger',
        default => ['draft' => '', 'sent' => 'badge-info', 'partial' => 'badge-warning', 'paid' => 'badge-success', 'cancelled' => ''][$invoice->status] ?? '',
    };
    $sentIcon = $invoice->status === 'sent' && ! $invoice->isCredit() && ! $invoice->isOverdue();
    $seen = $sentIcon && $invoice->viewed_at;
    $statusIcon = match (true) {
        $invoice->isCredit() => 'receipt',
        $invoice->isOverdue() => 'warning',
        $sentIcon => $seen ? 'eye' : 'send',
        default => ['partial' => 'clock', 'paid' => 'check-circle', 'cancelled' => 'x'][$invoice->status] ?? 'note',
    };
@endphp
<span class="badge {{ $invoiceBadge }}" @if ($seen) title="Vue par le client le {{ $invoice->viewed_at->format('d/m/Y à H:i') }}" @endif><x-icon :name="$statusIcon" class="badge-icon" />{{ $invoice->statusLabel() }}@if ($seen)<span class="visually-hidden"> et vue par le client</span>@endif</span>
