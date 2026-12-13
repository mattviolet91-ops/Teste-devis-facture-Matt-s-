@extends('layouts.app', ['title' => \App\Models\Intervention::KINDS[$intervention->kind] ?? 'Intervention'])

@php
    $client = $intervention->client;
    $phone = preg_replace('/\D/', '', (string) $client?->phone);
    $whatsappPhone = preg_match('/^0\d{9}$/', $phone) ? '33'.substr($phone, 1) : $phone;
    $address = $intervention->address();
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>{{ $intervention->title }}</h1>
            <p><span class="badge">{{ \App\Models\Intervention::KINDS[$intervention->kind] ?? 'Chantier' }}</span>
                @if ($intervention->participants->isNotEmpty() || (auth()->user()->isAdmin() && $intervention->user && $intervention->user_id !== auth()->id()))<span class="badge badge-info">{{ $intervention->peopleLabel(auth()->user()) }}</span>@endif
                @if ($client)<a href="{{ route('clients.show', $client) }}">{{ $client->displayName() }}</a>@endif
                · <span class="badge">{{ $intervention->statusLabel() }}</span></p>
        </div>
    </div>

    <div class="card">
        <ul class="stat-list">
            <li><span>Quand</span><strong>{{ ucfirst($intervention->whenLabel()) }}</strong></li>
            @if ($address)<li><span>Adresse</span><a href="{{ \App\Support\Maps::directions($address) }}" target="_blank" rel="noopener" data-nav="{{ $address }}">{{ $address }}</a></li>@endif
            @if ($client?->phone)<li><span>Téléphone</span><a href="tel:{{ $phone }}">{{ $client->phone }}</a></li>@endif
            @unless ($intervention->isAbsence())<li><span>Rappel</span><strong>{{ \App\Models\Intervention::REMINDERS[$intervention->remind_days ?? 0] ?? '—' }}{{ $intervention->remind_client && $client?->email ? ' · email au client' : '' }}{{ $intervention->reminder_sent_at ? ' (envoyé le '.$intervention->reminder_sent_at->format('d/m').')' : '' }}</strong></li>@endunless
            @if ($intervention->creator && $intervention->created_by !== auth()->id())<li><span>Ajouté par</span><strong>{{ $intervention->creator->name }}</strong></li>@endif
            @if ($intervention->project && auth()->user()->isAdmin())<li><span>Chantier</span><a href="{{ route('expenses.project', $intervention->project) }}">{{ $intervention->project->title }}</a></li>@elseif ($intervention->project)<li><span>Chantier</span><span>{{ $intervention->project->title }}</span></li>@endif
            @if ($intervention->quote)<li><span>Devis</span><a href="{{ route('quotes.show', $intervention->quote) }}">{{ $intervention->quote->number }}</a></li>@endif
            @if ($intervention->invoice && auth()->user()->canSee($intervention->invoice))<li><span>Facture</span><a href="{{ route('invoices.show', $intervention->invoice) }}">{{ $intervention->invoice->number }}</a></li>@endif
        </ul>
        @if ($intervention->notes)<p class="pre-line">{{ $intervention->notes }}</p>@endif
        <div class="action-bar">
            @php $editable = auth()->user()->canEdit($intervention); @endphp
            @unless ($editable)
                <p class="small muted" style="flex-basis:100%;margin:0">Rendez-vous géré par {{ $intervention->user?->name ?? 'le gérant' }} : vous pouvez le consulter, pas le modifier.</p>
            @endunless
            @if ($editable)
                <a class="btn btn-secondary" href="{{ route('planning.edit', $intervention) }}">Modifier</a>
            @endif
            @if ($editable && $intervention->status === 'planned' && ! $intervention->isAbsence())
                <form method="POST" action="{{ route('planning.update', $intervention) }}">
                    @csrf
                    @method('PUT')
                    @foreach (['kind', 'user_id', 'client_id', 'worksite_id', 'quote_id', 'project_id', 'invoice_id', 'location', 'title', 'start_time', 'end_time', 'notes'] as $f)<input type="hidden" name="{{ $f }}" value="{{ $intervention->$f }}">@endforeach
                    {{-- « Fait » : les personnes présentes ne changent pas (pas de « participants_form »). --}}
                    <input type="hidden" name="starts_on" value="{{ $intervention->starts_on->toDateString() }}">
                    <input type="hidden" name="ends_on" value="{{ $intervention->ends_on->toDateString() }}">
                    <input type="hidden" name="status" value="done">
                    <button class="btn btn-secondary" type="submit"><x-icon name="check" /> Fait</button>
                </form>
            @endif
            @unless ($intervention->isAbsence())
                <a class="btn btn-secondary" href="{{ route('planning.sheet', $intervention) }}"><x-icon name="note" /> Fiche chantier</a>
            @endunless
            <a class="btn btn-secondary" href="{{ route('planning.ics', $intervention) }}"><x-icon name="calendar" /> Ajouter à mon agenda</a>
            <a class="btn btn-secondary" href="{{ route('planning.index', ['date' => $intervention->starts_on->toDateString()]) }}">Voir la semaine</a>
            @if ($editable)
                <form method="POST" action="{{ route('planning.destroy', $intervention) }}" data-confirm="Supprimer du planning ?">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-secondary" type="submit"><x-icon name="trash" /> Supprimer</button>
                </form>
            @endif
        </div>
    </div>

    @if ($roadPermit && $roadPermit['reasons'])
        {{-- Benne ou échafaudage du métré : autorisation de voirie à demander à la mairie. --}}
        <div class="card" id="voirie">
            <div class="card-head"><h2><x-icon name="truck" class="card-title-icon" /> Autorisation de voirie</h2>
                <span class="badge {{ $roadPermit['state'] ? 'badge-success' : 'badge-warning' }}">{{ \App\Services\RoadPermits::STATES[$roadPermit['state']] ?? 'À demander' }}</span></div>
            <p class="small" style="margin-top:0">Prévu au métré du devis : {{ implode(', ', $roadPermit['reasons']) }}. Sur la rue ou le trottoir, il faut l'autorisation de la mairie (arrêté de voirie), souvent 2 à 3 semaines avant.</p>
            @if (auth()->user()->canEdit($intervention))
                <div class="form-actions">
                    @foreach ($roadPermit['state'] ? ['' => 'Remettre le rappel'] : \App\Services\RoadPermits::STATES as $state => $label)
                        <form method="POST" action="{{ route('planning.road-permit', $intervention) }}">
                            @csrf
                            <input type="hidden" name="state" value="{{ $state }}">
                            <button class="btn btn-secondary btn-sm" type="submit">{{ $label }}</button>
                        </form>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if ($weather)
    <div class="card">
        <h2>Météo</h2>
        <ul class="stat-list">
            @foreach ($weather as $date => $meteo)
                <li>
                    <span>{{ ucfirst(\Illuminate\Support\Carbon::parse($date)->locale('fr')->isoFormat('dddd D MMMM')) }}</span>
                    <strong>
                        {{ \App\Services\WeatherService::summary($meteo) }}
                        @foreach ($meteo['alerts'] as $alert)<br><span class="badge badge-warning">⚠ {{ $alert }}</span>@endforeach
                    </strong>
                </li>
            @endforeach
        </ul>
        <p class="muted small" style="margin:.5rem 0 0">Prévisions pour 7 h – 19 h, mises à jour toutes les heures · données MET Norway.</p>
    </div>
    @endif

    @if ($client && auth()->user()->canEdit($intervention))
    <div class="card">
        <h2>Comment nous a-t-il connus ?</h2>
        <form method="POST" action="{{ route('planning.source', $intervention) }}" class="form-grid cols-2">
            @csrf
            @method('PUT')
            <x-select name="source" label="Provenance" :options="\App\Models\Client::SOURCES" :value="$client->source" placeholder="Non renseignée" />
            <x-field name="source_detail" label="Précision" :value="$client->source_detail" placeholder="ex. recommandé par M. Martin" />
            <div class="span-2"><button class="btn btn-secondary" type="submit"><x-icon name="check" /> Enregistrer</button></div>
        </form>
    </div>
    @endif

    @if ($message)
    <div class="card" data-share>
        @csrf
        <h2>Prévenir le client</h2>
        <p class="muted small">Message de confirmation prêt, modifiable (modèle dans @if (auth()->user()->canOpen('settings.emails'))<a href="{{ route('settings.emails') }}#sms">Réglages → Emails</a>@else Réglages → Emails, réservé au gérant @endif).</p>
        <div class="field">
            <label for="intervention-message">Message</label>
            <textarea id="intervention-message" rows="7" data-share-message>{{ $message }}</textarea>
        </div>
        <div class="share-buttons">
            <a class="btn" href="#" data-share-to="whatsapp" data-phone="{{ $whatsappPhone }}" @if (! $phone) aria-disabled="true" @endif><x-icon name="whatsapp" /> WhatsApp</a>
            <a class="btn" href="#" data-share-to="sms" data-phone="{{ $phone }}"><x-icon name="sms" /> SMS</a>
            <button class="btn btn-secondary" type="button" data-share-to="copy"><x-icon name="copy" /> Copier</button>
        </div>
    </div>
    @endif
    @if ($client)
        <div class="action-bar">
            @if ($intervention->isAppointment())
                <a class="btn" href="{{ route('quotes.create', ['client' => $client->id]) }}"><x-icon name="file" /> Faire le devis</a>
            @endif
            @if ($intervention->report)
                @if (auth()->user()->canSee($intervention->report))
                    <a class="btn btn-secondary" href="{{ route('reports.show', $intervention->report) }}"><x-icon name="note" /> Rapport d'intervention</a>
                @endif
            @else
                <a class="btn btn-secondary" href="{{ route('reports.create', ['intervention' => $intervention->id]) }}"><x-icon name="note" /> Faire le rapport d'intervention</a>
            @endif
            <a class="btn btn-secondary" href="{{ route('reports.create', ['intervention' => $intervention->id, 'type' => 'verification']) }}"><x-icon name="check-circle" /> Rapport de vérification</a>
        </div>
    @endif
@endsection
