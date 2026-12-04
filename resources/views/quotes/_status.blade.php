@php
    $classes = ['draft' => '', 'sent' => 'badge-info', 'accepted' => 'badge-success', 'refused' => 'badge-danger', 'expired' => 'badge-warning', 'replaced' => '', 'not_chosen' => ''];
    $seen = $quote->status === 'sent' && $quote->viewed_at;
    $statusIcon = match ($quote->status) {
        'sent' => $seen ? 'eye' : 'send',
        'accepted' => 'check-circle',
        'refused' => 'x',
        'expired' => 'clock',
        'replaced' => 'copy',
        'not_chosen' => 'minus',
        default => 'note',
    };
@endphp
<span class="badge {{ $classes[$quote->status] ?? '' }}" @if ($seen) title="Vu par le client le {{ $quote->viewed_at->format('d/m/Y à H:i') }}" @endif><x-icon :name="$statusIcon" class="badge-icon" />{{ $quote->statusLabel() }}@if ($seen)<span class="visually-hidden"> et vu par le client</span>@endif</span>
