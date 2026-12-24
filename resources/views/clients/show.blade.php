@extends('layouts.app', ['title' => $client->displayName()])

@php
    use App\Models\Client;
    use App\Models\Worksite;
    use App\Support\Phone;
@endphp

@section('content')
    <div class="client-head card">
        <x-avatar :client="$client" size="lg" />
        <div class="client-head-main">
            <h1>{{ $client->displayName() }}</h1>
            <p class="muted">
                {{ Client::TYPES[$client->type] }}
                @if ($client->contactName()) · Contact : {{ $client->contactName() }} @endif
            </p>
            <span class="badge {{ $client->status === 'client' ? 'badge-success' : '' }}">{{ Client::STATUSES[$client->status] }}</span>
        </div>
        <a class="btn btn-secondary btn-sm" href="{{ route('clients.edit', $client) }}">Modifier</a>
    </div>

    <div class="quick-actions">
        @if ($client->phone)
            <a class="quick-action" href="{{ Phone::href($client->phone) }}"><x-icon name="phone" /> Appeler</a>
            <a class="quick-action" href="sms:{{ preg_replace('/\s/', '', $client->phone) }}"><x-icon name="sms" /> SMS</a>
        @endif
        @if ($client->email)
            <a class="quick-action" href="{{ route('emails.create', ['client' => $client->id]) }}"><x-icon name="mail" /> Email</a>
        @endif
        <a class="quick-action" href="{{ route('quotes.create', ['client' => $client->id]) }}"><x-icon name="file" /> Nouveau devis</a>
        <a class="quick-action" href="{{ route('planning.create', ['type' => 'rdv', 'client' => $client->id]) }}"><x-icon name="calendar" /> Rendez-vous</a>
        <a class="quick-action" href="{{ route('photos.simulator', ['client' => $client->id]) }}"><x-icon name="palette" /> Simulation couleur</a>
        @if (auth()->user()->isAdmin())
            <a class="quick-action" href="{{ route('payments.requests.create', ['client' => $client->id]) }}"><x-icon name="wallet" /> Encaisser</a>
        @endif
    </div>

    <div class="grid grid-2">
        <div class="card">
            <div class="card-head"><h2><x-icon name="user" class="card-title-icon" /> Coordonnées</h2></div>
            <dl class="details">
                @if ($client->phone)<dt>Téléphone</dt><dd><a href="{{ Phone::href($client->phone) }}">{{ $client->phone }}</a></dd>@endif
                @if ($client->phone_2)<dt>Autre téléphone</dt><dd><a href="{{ Phone::href($client->phone_2) }}">{{ $client->phone_2 }}</a></dd>@endif
                @if ($client->email)<dt>Email</dt><dd><a href="mailto:{{ $client->email }}">{{ $client->email }}</a></dd>@endif
                @if ($client->fullAddress())<dt>Adresse</dt><dd>{{ $client->fullAddress() }}</dd>@endif
                @if ($client->creator && $client->created_by !== auth()->id())<dt>Ajouté par</dt><dd>{{ $client->creator->name }}</dd>@endif
                @if ($client->source)<dt>Provenance</dt><dd>{{ Client::SOURCES[$client->source] }}@if ($client->source_detail) — {{ $client->source_detail }}@endif</dd>@endif
                <dt>Créé le</dt><dd>{{ $client->created_at->format('d/m/Y') }}</dd>
            </dl>
            @if ($client->notes)
                <h3>Notes</h3>
                <p class="pre-line">{{ $client->notes }}</p>
            @endif
        </div>

        <div class="card">
            <div class="card-head">
                <h2><x-icon name="house" class="card-title-icon" /> Chantiers</h2>
                <a class="btn btn-secondary btn-sm" href="{{ route('worksites.create', $client) }}"><x-icon name="plus" /> Ajouter</a>
            </div>
            @forelse ($client->worksites as $worksite)
                <article class="worksite" id="chantier-{{ $worksite->id }}">
                    <div class="worksite-head">
                        <div>
                            <strong>{{ $worksite->label ?: 'Chantier' }}</strong>
                            <div>{{ $worksite->fullAddress() }}</div>
                        </div>
                        <a class="btn btn-secondary btn-sm" href="{{ route('worksites.edit', $worksite) }}">Modifier</a>
                    </div>
                    <div class="chips chips-wrap">
                        <a class="chip" href="{{ $worksite->mapsUrl() }}" target="_blank" rel="noopener" data-nav="{{ $worksite->fullAddress() }}"><x-icon name="navigation" /> Itinéraire</a>
                        <a class="chip" href="{{ route('photos.worksite', $worksite) }}"><x-icon name="camera" /> Photos ({{ $worksite->photos->count() }})</a>
                        @if ($worksite->photos->isNotEmpty() && auth()->user()->canOpen('site-posts.create'))
                            <a class="chip" href="{{ route('site-posts.create', ['worksite' => $worksite->id]) }}"><x-icon name="globe" /> Publier sur le site</a>
                        @endif
                        @if ($worksite->contact_phone)
                            <a class="chip" href="{{ Phone::href($worksite->contact_phone) }}"><x-icon name="phone" /> {{ $worksite->contact_name ?: 'Contact sur place' }}</a>
                        @endif
                    </div>
                    @if ($worksite->hasRoofDetails())
                        <dl class="details compact">
                            @if ($worksite->roof_type)<dt>Couverture</dt><dd>{{ Worksite::ROOF_TYPES[$worksite->roof_type] }}</dd>@endif
                            @if ($worksite->roof_surface)<dt>Surface</dt><dd>{{ rtrim(rtrim(number_format((float) $worksite->roof_surface, 2, ',', ' '), '0'), ',') }} m²</dd>@endif
                            @if ($worksite->roof_pitch)<dt>Pente</dt><dd>{{ $worksite->roof_pitch }}</dd>@endif
                            @if ($worksite->levels !== null)<dt>Niveaux</dt><dd>{{ $worksite->levels }}</dd>@endif
                            @if ($worksite->accessibility)<dt>Accès</dt><dd>{{ Worksite::ACCESSIBILITY[$worksite->accessibility] }}</dd>@endif
                        </dl>
                    @endif
                    @if ($worksite->access_notes)
                        <p class="small pre-line"><strong>Accès :</strong> {{ $worksite->access_notes }}</p>
                    @endif
                    @if ($worksite->notes)
                        <p class="small muted pre-line">{{ $worksite->notes }}</p>
                    @endif
                    @if ($worksite->photos->isNotEmpty())
                        <a class="photo-strip" href="{{ route('photos.worksite', $worksite) }}">
                            @foreach ($worksite->photos->take(6) as $photo)
                                <img src="{{ route('photos.file', [$photo, 'mini']) }}" alt="{{ $photo->caption ?: $photo->categoryLabel() }}" loading="lazy">
                            @endforeach
                        </a>
                    @endif
                </article>
            @empty
                <p class="muted">Aucun chantier. <a href="{{ route('worksites.create', $client) }}">Ajouter l'adresse des travaux</a></p>
            @endforelse
        </div>
    </div>

    <div class="card">
        <div class="card-head">
            <h2><x-icon name="quote" class="card-title-icon" /> Devis</h2>
            <a class="btn btn-secondary btn-sm" href="{{ route('quotes.create', ['client' => $client->id]) }}"><x-icon name="plus" /> Nouveau</a>
        </div>
        @if ($client->quotes->isEmpty())
            <p class="muted" style="margin:0">Aucun devis pour ce client.</p>
        @else
            <ul class="stat-list">
                @foreach ($client->quotes as $quote)
                    <li>
                        <a href="{{ route('quotes.show', $quote) }}">{{ $quote->displayNumber() }} — {{ $quote->title ?: 'Sans objet' }}</a>
                        <span>@include('quotes._status') <strong>{{ \App\Support\Money::format($quote->total_ttc) }}</strong></span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    @if (auth()->user()->canOpen('invoices.index'))
    <div class="card">
        <div class="card-head">
            <h2><x-icon name="receipt" class="card-title-icon" /> Factures</h2>
            <a class="btn btn-secondary btn-sm" href="{{ route('invoices.create', ['client' => $client->id]) }}"><x-icon name="plus" /> Nouvelle</a>
        </div>
        @if ($client->invoices->isEmpty())
            <p class="muted" style="margin:0">Aucune facture pour ce client.</p>
        @else
            <ul class="stat-list">
                @foreach ($client->invoices as $invoice)
                    <li>
                        <a href="{{ route('invoices.show', $invoice) }}">{{ $invoice->kindLabel() }} {{ $invoice->displayNumber() }}</a>
                        <span>@include('invoices._status') <strong>{{ $invoice->isCredit() ? '− ' : '' }}{{ \App\Support\Money::format($invoice->total_ttc) }}</strong></span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
    @endif

    @if ($client->wixArchives->isNotEmpty() && auth()->user()->isAdmin())
        <details class="card fold" id="historique-wix" data-fold>
            <summary class="card-head"><h2><x-icon name="archive" class="card-title-icon" /> Historique Wix</h2><span class="muted small">{{ $client->wixArchives->count() }} document(s) <x-icon name="chevron-down" class="fold-chevron" /></span></summary>
            <p class="small" style="margin:0 0 .5rem"><a href="{{ route('archives.index') }}">Toutes les archives</a></p>
            <ul class="stat-list">
                @foreach ($client->wixArchives as $archive)
                    <li>
                        <a href="{{ route('archives.show', $archive) }}" target="_blank" rel="noopener">{{ $archive->label() }}{{ $archive->issue_date ? ' — '.$archive->issue_date->format('d/m/Y') : '' }}</a>
                        <span>@if ($archive->status)<span class="badge">{{ $archive->status }}</span>@endif <strong>{{ \App\Support\Money::format($archive->total) }}</strong></span>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    @php
        // Certificats : réservés au gérant ; un commercial ne voit que les rapports qu'il a faits.
        $isManager = auth()->user()->isAdmin();
        $reports = $client->reports->filter(fn ($r) => $isManager || (! $r->isManagerOnly() && auth()->user()->canSee($r)));
    @endphp
    <div class="card" id="rapports">
        <div class="card-head"><h2><x-icon name="note" class="card-title-icon" /> Rapports et certificats</h2><button class="btn btn-secondary btn-sm" type="button" data-open-sheet="report-dialog"><x-icon name="plus" /> Nouveau</button></div>
        @if ($reports->isNotEmpty())
            <ul class="stat-list">
                @foreach ($reports as $report)
                    <li>
                        <a href="{{ route('reports.show', $report) }}">{{ $report->documentTitle() }}{{ $report->number ? ' '.$report->number : '' }} <span class="muted small">· {{ $report->title }} ({{ $report->visit_date->format('d/m/Y') }})</span></a>
                        <span class="small">{{ $report->sent_at ? 'Envoyé' : 'Pas encore envoyé' }}</span>
                    </li>
                @endforeach
            </ul>
        @else
            <p class="muted small" style="margin:0">Rapport d'intervention (urgence, recherche de fuite), rapport de vérification de la toiture{{ $isManager ? ', certificat d\'entretien ou de travaux' : '' }} : un PDF pour le client, avec photos.</p>
        @endif
    </div>

    <dialog class="sheet" id="report-dialog" aria-labelledby="report-dialog-title">
        <div class="card-head">
            <h2 id="report-dialog-title">Nouveau document</h2>
            <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
        </div>
        <a class="sheet-item" href="{{ route('reports.create', ['client' => $client->id]) }}"><x-icon name="note" /> <span><strong>Rapport d'intervention</strong><br><span class="small muted">Constat, travaux réalisés, préconisations (assurance)</span></span></a>
        <a class="sheet-item" href="{{ route('reports.create', ['client' => $client->id, 'type' => 'verification']) }}"><x-icon name="check-circle" /> <span><strong>Rapport de vérification</strong><br><span class="small muted">État de chaque point de la toiture</span></span></a>
        @if ($isManager)
            <a class="sheet-item" href="{{ route('reports.create', ['client' => $client->id, 'type' => 'certificate']) }}"><x-icon name="shield" /> <span><strong>Certificat d'entretien / de travaux</strong><br><span class="small muted">Numéroté, à conserver par le client</span></span></a>
        @endif
    </dialog>

    <div class="card" id="metres">
        <div class="card-head"><h2><x-icon name="ruler" class="card-title-icon" /> Métrés</h2><a class="btn btn-secondary btn-sm" href="{{ route('measurements.create', ['client' => $client->id]) }}"><x-icon name="plus" /> Métré</a></div>
        @if ($measurements->isNotEmpty())
            <ul class="stat-list">
                @foreach ($measurements as $measurement)
                    <li>
                        <a href="{{ route('measurements.show', $measurement) }}">{{ $measurement->title }}</a>
                        <span class="muted small">{{ $measurement->updated_at->format('d/m/Y') }}</span>
                    </li>
                @endforeach
            </ul>
        @else
            <p class="muted small" style="margin:0">Surfaces de toiture, pignons, façades et quantités de matériaux, pour préparer le devis.</p>
        @endif
    </div>

    <div class="card" id="entretiens">
        <div class="card-head"><h2><x-icon name="tool" class="card-title-icon" /> Entretiens</h2><a class="small" href="{{ route('maintenance.index') }}">Tous les entretiens</a></div>
        @if ($client->maintenanceReminders->isNotEmpty())
            <ul class="stat-list">
                @foreach ($client->maintenanceReminders as $reminder)
                    <li>
                        <a href="{{ route('maintenance.show', $reminder) }}">{{ $reminder->label }} <span class="muted small">(fait le {{ $reminder->done_on->format('d/m/Y') }})</span></a>
                        <span class="small">{{ $reminder->statusLabel() }} · {{ $reminder->due_on->format('m/Y') }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
        <details>
            <summary class="small">Ajouter un rappel d'entretien</summary>
            <form method="POST" action="{{ route('maintenance.store', $client) }}" class="form-grid cols-2" style="margin-top:.5rem">
                @csrf
                <x-field name="label" label="Prestation" placeholder="ex. Démoussage de la toiture" class="span-2" required />
                <x-field name="done_on" label="Date des travaux" type="date" :value="today()->toDateString()" required />
                <x-select name="months" label="Relancer" :options="[12 => 'Après 1 an', 24 => 'Après 2 ans', 36 => 'Après 3 ans', 60 => 'Après 5 ans']" :value="36" :placeholder="false" />
                @if ($client->worksites->isNotEmpty())
                    <x-select name="worksite_id" label="Chantier" :options="$client->worksites->mapWithKeys(fn ($w) => [$w->id => $w->fullAddress()])" placeholder="—" class="span-2" />
                @endif
                <div class="form-actions span-2"><button class="btn btn-secondary" type="submit">Ajouter</button></div>
            </form>
        </details>
    </div>

    @include('documents._attachments', ['document' => $client])

    <details class="card fold" id="historique" data-fold>
        <summary class="card-head">
            <h2><x-icon name="clock" class="card-title-icon" /> Historique</h2>
            <span class="muted small">{{ $history->count() }} événement(s) <x-icon name="chevron-down" class="fold-chevron" /></span>
        </summary>
        @if ($history->isEmpty())
            <p class="muted">Aucun événement.</p>
        @else
            <ol class="timeline">
                @foreach ($history as $event)
                    <li>
                        <span class="muted small">{{ $event->created_at->format('d/m/Y H:i') }}</span>
                        <span>
                            {{ $event->description }}
                            @if (! empty($event->properties['modifications']))
                                <ul class="changes">
                                    @foreach ($event->properties['modifications'] as $change)
                                        <li><strong>{{ $change['champ'] }}</strong> : <del>{{ \Illuminate\Support\Str::limit($change['avant'], 80) }}</del> → {{ \Illuminate\Support\Str::limit($change['apres'], 80) }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ol>
        @endif
    </details>
@endsection
