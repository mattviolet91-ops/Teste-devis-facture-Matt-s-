@extends('layouts.app', ['title' => 'Planning de l\'équipe'])

@php
    // Journée de 7 h à 20 h : chaque heure est une case ; les rendez-vous sont placés à leur heure.
    $startHour = 7;
    $endHour = 20;
    $span = ($endHour - $startHour) * 60;
    $minutes = fn (?string $time) => $time ? ((int) substr($time, 0, 2)) * 60 + (int) substr($time, 3, 2) : null;
    $position = function ($item) use ($minutes, $startHour, $endHour, $span) {
        $start = $minutes($item->start_time) ?? $startHour * 60;
        $end = $item->isAppointment() ? ($minutes($item->end_time) ?? $start + 60) : $start + 30;
        $start = max($startHour * 60, min($start, $endHour * 60 - 30));
        $end = max($start + 30, min($end, $endHour * 60));

        return 'top: '.round(($start - $startHour * 60) / $span * 100, 3).'%; height: '.round(($end - $start) / $span * 100, 3).'%;';
    };
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Planning de l'équipe</h1>
            <p>{{ ucfirst($day->locale('fr')->isoFormat('dddd D MMMM YYYY')) }}</p>
        </div>
        <div class="action-bar" style="margin:0">
            <a class="btn btn-secondary" href="{{ route('planning.create', ['type' => 'absence', 'date' => $day->toDateString()]) }}"><x-icon name="plus" /> Absence</a>
        </div>
    </div>

    <div class="period-bar">
        <div class="chips" role="group" aria-label="Navigation">
            <a class="chip" href="{{ route('planning.index', ['vue' => 'equipe', 'date' => $previous]) }}" aria-label="Jour précédent">←</a>
            <a class="chip {{ $day->isToday() ? 'is-active' : '' }}" href="{{ route('planning.index', ['vue' => 'equipe']) }}">Aujourd'hui</a>
            <a class="chip" href="{{ route('planning.index', ['vue' => 'equipe', 'date' => $next]) }}" aria-label="Jour suivant">→</a>
            <a class="chip" href="{{ route('planning.index', ['vue' => 'semaine', 'date' => $day->toDateString()]) }}">Semaine</a>
            <a class="chip" href="{{ route('planning.index', ['vue' => 'mois', 'date' => $day->toDateString()]) }}">Mois</a>
            <a class="chip is-active" href="{{ route('planning.index', ['vue' => 'equipe', 'date' => $day->toDateString()]) }}"><x-icon name="users" /> Équipe</a>
        </div>
    </div>
    <p class="small muted" style="margin-top:0">Une colonne par personne. Touchez une heure libre pour y ajouter un rendez-vous ; les rayures signalent une absence.</p>

    <div class="team-scroll">
        <div class="team-grid" style="--people: {{ $people->count() }}">
            <div class="team-corner" aria-hidden="true"></div>
            @foreach ($people as $person)
                <div class="team-head">
                    <strong>{{ $person->id === auth()->id() ? 'Moi' : $person->name }}</strong>
                    <a class="icon-btn" href="{{ route('planning.index', ['pour' => $person->id, 'date' => $day->toDateString()]) }}" aria-label="Semaine de {{ $person->name }}"><x-icon name="calendar" /></a>
                </div>
            @endforeach

            <div class="team-label small muted">Journée</div>
            @foreach ($people as $person)
                @php $allDay = $items->get($person->id, collect())->filter(fn ($i) => $i->isAbsence() || $i->kind === 'chantier' || ! $i->start_time); @endphp
                <div class="team-allday">
                    @foreach ($allDay as $item)
                        <a class="team-item kind-{{ $item->kind }} status-{{ $item->status }}" href="{{ route('planning.show', $item) }}">{{ $item->isAbsence() ? 'Absent · '.$item->title : ($item->start_time ? $item->timeLabel().' · ' : '').$item->heading() }}</a>
                    @endforeach
                </div>
            @endforeach

            <div class="team-hours" aria-hidden="true">
                @for ($hour = $startHour; $hour < $endHour; $hour++)<span>{{ $hour }}h</span>@endfor
            </div>
            @foreach ($people as $person)
                @php
                    $list = $items->get($person->id, collect());
                    $timed = $list->filter(fn ($i) => in_array($i->kind, ['rdv', 'rappel'], true) && $i->start_time);
                    $absent = $list->contains(fn ($i) => $i->isAbsence());
                @endphp
                <div class="team-day {{ $absent ? 'is-absent' : '' }}">
                    @for ($hour = $startHour; $hour < $endHour; $hour++)
                        <a class="team-slot" href="{{ route('planning.create', ['type' => 'rdv', 'pour' => $person->id, 'date' => $day->toDateString(), 'heure' => sprintf('%02d:00', $hour)]) }}"
                            aria-label="Ajouter un rendez-vous à {{ $hour }} h pour {{ $person->id === auth()->id() ? 'moi' : $person->name }}"></a>
                    @endfor
                    @foreach ($timed as $item)
                        <a class="team-item kind-{{ $item->kind }} status-{{ $item->status }}" href="{{ route('planning.show', $item) }}" style="{{ $position($item) }}">
                            <strong>{{ $item->isAppointment() ? $item->timeRange() : $item->timeLabel() }}</strong> {{ $item->kind === 'rappel' ? $item->title : $item->heading() }}
                        </a>
                    @endforeach
                </div>
            @endforeach
        </div>
    </div>
@endsection
