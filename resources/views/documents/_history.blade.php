<details class="card fold" id="historique" data-fold>
    <summary class="card-head">
        <h2><x-icon name="clock" class="card-title-icon" /> Historique</h2>
        <span class="muted small">{{ $history->count() }} événement(s) <x-icon name="chevron-down" class="fold-chevron" /></span>
    </summary>
    <ol class="timeline">
        @foreach ($history as $event)
            <li><span class="muted small">{{ $event->created_at->format('d/m/Y H:i') }}</span><span>{{ $event->description }}</span></li>
        @endforeach
    </ol>
</details>
