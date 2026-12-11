@extends('layouts.app', ['title' => 'Accueil'])

@php
    use App\Support\Money;
    $periodLabel = match ($period) {
        'jour' => 'aujourd\'hui',
        'semaine' => 'cette semaine',
        'annee' => 'cette année',
        'perso' => 'du '.$from->format('d/m/Y').' au '.$to->format('d/m/Y'),
        default => 'ce mois-ci',
    };
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Bonjour {{ explode(' ', auth()->user()->name)[0] }}</h1>
            <p>{{ ucfirst(now()->locale('fr')->isoFormat('dddd D MMMM YYYY')) }}</p>
        </div>
    </div>

    @if ($insuranceAlert)
        <div class="alert {{ $insuranceLevel === 'danger' ? 'alert-error' : 'alert-warning' }}" role="alert">
            {{ $insuranceAlert }} <a href="{{ route('settings.insurance') }}">Mettre à jour l'assurance</a>
        </div>
    @endif

    @if ($newRequests && ! in_array('requests', \App\Support\Navigation::home(), true))
        <a class="alert alert-info kpi-link" href="{{ route('requests.index') }}" style="display:block"><strong>{{ $newRequests }} nouvelle{{ $newRequests > 1 ? 's' : '' }} demande{{ $newRequests > 1 ? 's' : '' }} de devis</strong> reçue{{ $newRequests > 1 ? 's' : '' }} depuis votre site. Voir →</a>
    @endif

    @if ($backupReminder)
        <div class="alert alert-info" role="status">Pensez à télécharger une copie de votre sauvegarde (une fois par semaine). <a href="{{ route('settings.backups') }}">Télécharger ma sauvegarde</a></div>
    @endif

    @if (auth()->user()->isAdmin())
        @php $start = \App\Support\GettingStarted::progress(auth()->user()); @endphp
        @if ($start['done'] < $start['total'])
            <a class="alert alert-info kpi-link" href="{{ route('guide') }}#bien-demarrer" style="display:block"><strong>Bien démarrer : {{ $start['done'] }} / {{ $start['total'] }} réglages faits.</strong> Voir ce qu'il reste →</a>
        @endif
    @endif

    @php $periodShown = false; @endphp
    <div class="home-blocks">
    @foreach (\App\Support\Navigation::home() as $block)
        @if (in_array($block, ['kpis', 'activity'], true) && ! $periodShown)
            @php $periodShown = true; @endphp
            <form method="GET" action="{{ route('dashboard') }}" class="period-bar">
                <div class="chips" role="group" aria-label="Période">
                    @foreach (\App\Http\Controllers\DashboardController::PERIODS as $key => $label)
                        <a class="chip {{ $period === $key ? 'is-active' : '' }}" href="{{ route('dashboard', ['periode' => $key]) }}">{{ $label }}</a>
                    @endforeach
                    <details class="period-custom" @if ($period === 'perso') open @endif>
                        <summary class="chip {{ $period === 'perso' ? 'is-active' : '' }}">Période…</summary>
                        <input type="hidden" name="periode" value="perso">
                        <input type="date" name="du" value="{{ $from->toDateString() }}" aria-label="Du">
                        <input type="date" name="au" value="{{ $to->toDateString() }}" aria-label="Au">
                        <button class="btn btn-sm" type="submit">OK</button>
                    </details>
                </div>
            </form>
        @endif
        @switch($block)
            @case('today')
            @php
                $isAdmin = auth()->user()->isAdmin();
                $calls = collect($isAdmin ? $overdue->map(fn ($i) => ['who' => $i->client, 'why' => 'Facture '.$i->number.' en retard', 'url' => route('reminders.show', $i)]) : [])
                    ->concat($toFollowUp->map(fn ($q) => ['who' => $q->client, 'why' => 'Devis '.$q->number.' sans réponse', 'url' => route('quotes.show', $q)]))
                    ->filter(fn ($c) => $c['who']?->phone)->take(4);
            @endphp
            <div class="card today">
                <div class="card-head"><h2>Aujourd'hui</h2><span class="muted small">{{ ucfirst(today()->locale('fr')->isoFormat('dddd D MMMM')) }}</span></div>
                @if ($today->isEmpty())
                    <p class="muted" style="margin:0">Aucun rendez-vous ni chantier aujourd'hui. <a href="{{ route('planning.create', ['type' => 'rdv']) }}">Ajouter un rendez-vous</a></p>
                @else
                    <ul class="today-list">
                        @foreach ($today as $item)
                            @php
                                $address = $item->address();
                                $phone = preg_replace('/\D/', '', (string) $item->client?->phone);
                                $meteo = $todayWeather[$item->id] ?? null;
                            @endphp
                            <li>
                                <a class="today-main" href="{{ route('planning.show', $item) }}">
                                    <strong>{{ $item->start_time ? $item->timeLabel().' · ' : '' }}{{ $item->heading() }}</strong>
                                    <span class="muted small">{{ $item->isAppointment() ? 'RDV · ' : '' }}{{ $item->title }}{{ $address ? ' · '.$address : '' }}</span>
                                    @if ($meteo)
                                        @if ($meteo['alerts'])<span class="weather-alert">⚠ {{ implode(' · ', $meteo['alerts']) }}</span>
                                        @else<span class="small muted">Météo : {{ \App\Services\WeatherService::summary($meteo) }}</span>@endif
                                    @endif
                                </a>
                                <span class="today-actions">
                                    @if ($address)<a class="btn btn-secondary btn-sm" href="{{ \App\Support\Maps::directions($address) }}" target="_blank" rel="noopener" data-nav="{{ $address }}"><x-icon name="navigation" /> Itinéraire</a>@endif
                                    @if ($phone)<a class="btn btn-secondary btn-sm" href="tel:{{ $phone }}"><x-icon name="phone" /> Appeler</a>@endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($calls->isNotEmpty())
                    <h3 class="small muted" style="margin-top:1rem">Appels à passer</h3>
                    <ul class="stat-list">
                        @foreach ($calls as $call)
                            <li>
                                <a href="{{ $call['url'] }}">{{ $call['who']->displayName() }} <span class="muted small">· {{ $call['why'] }}</span></a>
                                <a class="btn btn-secondary btn-sm" href="tel:{{ preg_replace('/\D/', '', $call['who']->phone) }}"><x-icon name="phone" /> Appeler</a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
                @break
            @case('tip')
            @php $tip = \App\Support\Guide::tipOfTheDay(auth()->user()); @endphp
            @if ($tip)
                <div class="card tip-card">
                    <x-icon name="help" />
                    <div>
                        <h2 class="small muted" style="margin:0">Astuce du jour · {{ $tip['title'] }}</h2>
                        <p>{{ $tip['text'] }}</p>
                        <a class="small" href="{{ route('guide') }}#{{ $tip['section'] }}">En savoir plus dans le guide →</a>
                    </div>
                </div>
            @endif
                @break
            @case('kpis')
            @php $admin = auth()->user()->isAdmin(); @endphp
            <div class="kpi-grid">
                <a class="kpi-tile kpi-hero tone-warning" href="{{ route('invoices.index', ['status' => 'unpaid']) }}">
                    <span class="kpi-icon"><x-icon name="wallet" /></span>
                    <span class="label">Montant à encaisser</span>
                    <span class="value">{{ Money::format($kpis['to_collect']) }}</span>
                    @if ($stats['overdue_invoices'])<span class="kpi-note is-danger">{{ $stats['overdue_invoices'] }} facture(s) en retard</span>@endif
                </a>
                <a class="kpi-tile tone-info" href="{{ route('quotes.index', ['status' => 'sent']) }}">
                    <span class="kpi-icon"><x-icon name="quote" /></span>
                    <span class="label">Devis en attente de réponse</span>
                    <span class="value">{{ $kpis['pending_quotes'] }}</span>
                    @if ($kpis['pending_amount'])<span class="kpi-note">{{ Money::format($kpis['pending_amount']) }} au total</span>@endif
                </a>
                <a class="kpi-tile tone-success" href="{{ route('payments.index') }}">
                    <span class="kpi-icon"><x-icon name="check-circle" /></span>
                    <span class="label">Encaissé {{ $periodLabel }} (TTC)</span>
                    <span class="value">{{ Money::format($kpis['collected']) }}</span>
                </a>
                @if ($admin)
                    <a class="kpi-tile tone-neutral" href="{{ route('expenses.index') }}">
                        <span class="kpi-icon"><x-icon name="cart" /></span>
                        <span class="label">Frais {{ $periodLabel }} (TTC)</span>
                        <span class="value">{{ Money::format($kpis['spent']) }}</span>
                        <span class="kpi-note">Chantiers et frais généraux</span>
                    </a>
                    <a class="kpi-tile {{ $kpis['gain'] < 0 ? 'tone-danger' : 'tone-accent' }}" href="{{ route('expenses.index') }}">
                        <span class="kpi-icon"><x-icon name="chart" /></span>
                        <span class="label">Gain {{ $periodLabel }} (TTC)</span>
                        <span class="value">{{ Money::format($kpis['gain']) }}</span>
                        <span class="kpi-note">Encaissé {{ Money::format($kpis['collected']) }} − frais {{ Money::format($kpis['spent']) }}</span>
                    </a>
                @endif
            </div>
                @break
            @case('activity')
            <div class="card">
                <div class="card-head"><h2>Activité {{ $periodLabel }}</h2><a class="small" href="{{ route('statistics') }}">Provenance</a></div>
                <ul class="stat-list">
                    <li><span>CA facturé (HT)</span><strong>{{ Money::format($kpis['revenue']) }}</strong></li>
                    <li><span>Encaissé (TTC)</span><strong>{{ Money::format($kpis['collected']) }}</strong></li>
                    @if (auth()->user()->isAdmin())
                        <li><span>Frais (TTC)</span><strong>{{ Money::format($kpis['spent']) }}</strong></li>
                        <li><span>Gain (TTC)</span><strong>{{ Money::format($kpis['gain']) }}</strong></li>
                    @endif
                    <li><span>Devis envoyés</span><strong>{{ $stats['sent_quotes'] }}</strong></li>
                    <li><span>Devis acceptés</span><strong>{{ $stats['accepted_quotes'] }}{{ $stats['accepted_amount'] ? ' · '.Money::format($stats['accepted_amount']) : '' }}</strong></li>
                    <li><span>Devis refusés</span><strong>{{ $stats['refused_quotes'] }}</strong></li>
                    <li><span>Factures payées</span><strong>{{ $stats['paid_invoices'] }}</strong></li>
                    <li><span>Factures à encaisser (toutes)</span><strong>{{ $stats['unpaid_invoices'] }}</strong></li>
                    <li><span>CA de l'année (HT)</span><strong>{{ Money::format($stats['year_revenue']) }}</strong></li>
                </ul>
            </div>
                @break
            @case('todo')
            <div class="card">
                <div class="card-head"><h2>À faire</h2></div>
                @php if (! auth()->user()->isAdmin()) { $overdue = collect(); } @endphp
                @if ($overdue->isEmpty() && $toFollowUp->isEmpty() && $toSign->isEmpty() && $toCollect->isEmpty() && $toAttach->isEmpty() && $toPermit->isEmpty())
                    <p class="muted" style="margin:0">Rien d'urgent. 👍</p>
                @endif
                @if ($toPermit->isNotEmpty())
                    <h3 class="small muted">Autorisations de voirie à demander (benne, échafaudage)</h3>
                    <ul class="stat-list">
                        @foreach ($toPermit as $row)
                            @php $permitFor = $row['intervention']; @endphp
                            <li>
                                <a href="{{ route('planning.show', $permitFor) }}#voirie">{{ $permitFor->title }}{{ $permitFor->client ? ' · '.$permitFor->client->displayName() : '' }}</a>
                                <span class="small">chantier le {{ $permitFor->starts_on->format('d/m') }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($overdue->isNotEmpty())
                    <h3 class="small muted">Factures en retard</h3>
                    <ul class="stat-list">
                        @foreach ($overdue as $invoice)
                            <li>
                                <a href="{{ route('invoices.show', $invoice) }}">{{ $invoice->number }} · {{ $invoice->client?->displayName() }}</a>
                                <span><strong>{{ Money::format($invoice->balance()) }}</strong> <a class="small" href="{{ route('reminders.show', $invoice) }}">Relancer</a></span>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($toSign->isNotEmpty())
                    <h3 class="small muted">Documents à faire signer</h3>
                    <ul class="stat-list">
                        @foreach ($toSign as $attachment)
                            @php [$routeName, $routeId] = $attachment->adminRoute(); @endphp
                            <li>
                                <a href="{{ route($routeName, $routeId) }}#documents">{{ $attachment->name }} · {{ $attachment->client?->displayName() }}</a>
                                <span class="small">{{ $attachment->viewed_at ? 'ouvert' : 'pas ouvert' }} · depuis le {{ $attachment->signature_requested_at->format('d/m') }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($toAttach->isNotEmpty())
                    <h3 class="small muted">Encaissements à rattacher à une facture</h3>
                    <ul class="stat-list">
                        @foreach ($toAttach as $waiting)
                            <li>
                                <a href="{{ route('payments.index') }}#a-rattacher">{{ $waiting->label ?: 'Encaissement' }} · {{ $waiting->client?->displayName() }}</a>
                                <span><strong>{{ Money::format($waiting->amount) }}</strong> <span class="small">le {{ $waiting->paid_at->format('d/m') }}</span></span>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($toCollect->isNotEmpty())
                    <h3 class="small muted">Liens de paiement en attente</h3>
                    <ul class="stat-list">
                        @foreach ($toCollect as $pending)
                            <li>
                                <a href="{{ route('payments.requests.show', $pending) }}">{{ $pending->label }} · {{ $pending->client?->displayName() }}</a>
                                <span><strong>{{ Money::format($pending->amount) }}</strong> <span class="small">{{ $pending->viewed_at ? 'ouvert' : 'pas ouvert' }}</span></span>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($toFollowUp->isNotEmpty())
                    <h3 class="small muted">Devis sans réponse depuis plus de 7 jours</h3>
                    <ul class="stat-list">
                        @foreach ($toFollowUp as $quote)
                            <li>
                                <a href="{{ route('quotes.show', $quote) }}">{{ $quote->number }} · {{ $quote->client?->displayName() }}</a>
                                <span class="small">{{ $quote->viewed_at ? 'consulté' : 'pas ouvert' }} · <a href="{{ route('emails.create', ['devis' => $quote->id, 'relance' => 1]) }}">Relancer</a></span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
                @break
            @case('planning')
            @if ($nextInterventions->isNotEmpty())
                <div class="card">
                    <div class="card-head"><h2>Prochains rendez-vous et chantiers</h2><a class="small" href="{{ route('planning.index') }}">Planning</a></div>
                    <ul class="stat-list">
                        @foreach ($nextInterventions as $item)
                            <li>
                                <a href="{{ route('planning.show', $item) }}">{{ $item->isAppointment() ? 'RDV · ' : '' }}{{ $item->heading() }} <span class="muted small">· {{ $item->title }}</span></a>
                                <span class="small">{{ $item->starts_on->isToday() ? 'aujourd\'hui' : ($item->starts_on->isTomorrow() ? 'demain' : $item->starts_on->locale('fr')->isoFormat('ddd D MMM')) }}{{ $item->start_time ? ' · '.$item->timeLabel() : '' }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
                @break
            @case('requests')
                <div class="card">
                    <div class="card-head"><h2>Demandes de devis{{ $newRequests ? ' ('.$newRequests.')' : '' }}</h2><a class="small" href="{{ route('requests.index') }}">Tout voir</a></div>
                    @if ($latestRequests->isEmpty())
                        <p class="muted" style="margin:0">Aucune nouvelle demande.</p>
                    @else
                        <ul class="stat-list">
                            @foreach ($latestRequests as $item)
                                @php $city = $item->worksite?->city ?? $item->client->city; @endphp
                                <li>
                                    <a href="{{ route('requests.show', $item) }}"><strong>{{ $item->client->displayName() }}</strong>
                                        <span class="muted small">· {{ $item->worksLabel() ?: 'voir le message' }}{{ $city ? ' · '.$city : '' }}</span></a>
                                    <span class="small muted">{{ $item->created_at->isToday() ? $item->created_at->format('H:i') : $item->created_at->format('d/m') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                @break
            @case('shortcuts')
            <div class="card">
                <div class="card-head"><h2>Raccourcis</h2></div>
                <div class="shortcut-grid">
                    <a class="shortcut" href="{{ route('quotes.create') }}"><x-icon name="quote" /> <span>Devis</span></a>
                    <a class="shortcut" href="{{ route('measurements.create') }}"><x-icon name="ruler" /> <span>Métré</span></a>
                    <a class="shortcut" href="{{ route('photos.index') }}"><x-icon name="camera" /> <span>Photo</span></a>
                    <a class="shortcut" href="{{ route('photos.simulator') }}"><x-icon name="palette" /> <span>Couleur</span></a>
                    <a class="shortcut" href="{{ route('planning.create', ['type' => 'rdv']) }}"><x-icon name="calendar" /> <span>Rendez-vous</span></a>
                    <a class="shortcut" href="{{ route('clients.create') }}"><x-icon name="user-plus" /> <span>Client</span></a>
                    @if (auth()->user()->canOpen('invoices.create'))<a class="shortcut" href="{{ route('invoices.create') }}"><x-icon name="receipt" /> <span>Facture</span></a>@endif
                </div>
            </div>
                @break
            @case('payments')
            @if ($lastPayments->isNotEmpty())
                <div class="card">
                    <div class="card-head"><h2>Derniers paiements</h2><a class="small" href="{{ route('payments.index') }}">Tout voir</a></div>
                    <ul class="stat-list">
                        @foreach ($lastPayments as $payment)
                            <li>
                                <span>{{ $payment->client?->displayName() }} <span class="muted small">· {{ $payment->paid_at->format('d/m/Y') }} · {{ $payment->methodLabel() }}</span></span>
                                <strong>{{ Money::format($payment->amount) }}</strong>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
                @break
        @endswitch
    @endforeach
    </div>

    @if (auth()->user()->isAdmin())
        <p class="small muted" style="margin-top:1rem;text-align:center"><a href="{{ route('settings.display') }}">Personnaliser l'accueil et la barre du bas</a></p>
    @endif
@endsection
