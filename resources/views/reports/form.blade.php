@extends('layouts.app', ['title' => ($report->exists ? 'Modifier — ' : '').\App\Models\Report::KINDS[$report->kind()]])

@php
    use App\Models\Report;
    $kind = $report->kind();
    $worksites = $client->worksites()->get();
    $intro = match ($kind) {
        'verification' => 'État de chaque point de la toiture, état général et préconisations. Les photos s\'ajoutent à l\'étape suivante.',
        'certificate' => 'Certificat numéroté, à remettre au client (assurance, location, vente). Votre nom n\'y figure pas : seulement l\'entreprise.',
        'reception' => 'Le client signe ensuite, sur place ou en ligne. La date de réception fait courir les garanties.',
        default => 'Constat, travaux et préconisations, avec photos. Les photos s\'ajoutent à l\'étape suivante.',
    };
    $dateLabel = match ($kind) {
        'verification' => 'Date de la visite',
        'certificate' => 'Date de l\'entretien ou de fin des travaux',
        'reception' => 'Date de la réception',
        default => 'Date de l\'intervention',
    };
    $quotes = $documents['quotes'];
    $invoices = $documents['invoices'];
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>{{ ($report->exists ? 'Modifier — ' : '').Report::KINDS[$kind] }}{{ $report->number ? ' '.$report->number : '' }}</h1>
            <p>{{ $client->displayName() }} · {{ $intro }}</p>
        </div>
    </div>

    @include('documents._errors')

    <form method="POST" action="{{ $report->exists ? route('reports.update', $report) : route('reports.store') }}" class="card report-form">
        @csrf
        @if ($report->exists) @method('PUT') @endif
        <input type="hidden" name="kind" value="{{ $kind }}">
        <input type="hidden" name="client_id" value="{{ $client->id }}">
        <input type="hidden" name="intervention_id" value="{{ $report->intervention_id }}">
        <div class="form-grid cols-2">
            <x-field name="title" label="Objet" :value="$report->title" required class="span-2"
                :placeholder="match ($kind) { 'verification' => 'ex. Vérification de la toiture avant vente', 'certificate' => 'ex. Entretien annuel de la toiture', 'reception' => 'ex. Réfection de la couverture', default => 'ex. Recherche de fuite' }" />
            <x-field name="visit_date" :label="$dateLabel" type="date" :value="$report->visit_date?->toDateString()" required />
            @if ($worksites->isNotEmpty())
                <x-select name="worksite_id" label="Lieu" :options="$worksites->mapWithKeys(fn ($w) => [$w->id => $w->label ?: $w->fullAddress()])->all()" :value="$report->worksite_id" placeholder="Adresse du client" />
            @endif
        </div>

        @if ($kind === 'intervention')
            <div class="form-grid" style="margin-top:1rem">
                <x-field name="findings" label="Constat" type="textarea" rows="6" :value="$report->findings" required
                    placeholder="ex. Infiltration au droit de la souche de cheminée : solin fissuré, 3 tuiles cassées côté nord, traces d'humidité sur la charpente." />
                <x-field name="work_done" label="Travaux réalisés" type="textarea" rows="5" :value="$report->work_done"
                    placeholder="ex. Bâchage de mise en sécurité, remplacement des 3 tuiles, reprise provisoire du solin." />
                <x-field name="recommendations" label="Préconisations" type="textarea" rows="5" :value="$report->recommendations"
                    placeholder="ex. Réfection complète du solin en zinc à prévoir (devis à suivre). Contrôle de la charpente après séchage." />
            </div>
            <p class="hint">Laissez une ligne vide entre deux paragraphes.</p>
        @elseif ($kind === 'verification')
            <h2 style="margin-top:1.25rem">Points contrôlés</h2>
            <p class="small muted" style="margin-top:0">Choisissez l'état de chaque point vu ; laissez « — » pour un point non contrôlé (il n'est pas imprimé). Liste modifiable dans Réglages → Documents.</p>
            <div class="check-list">
                @foreach ([...$items, ['label' => '', 'state' => null, 'comment' => null, 'custom' => true], ['label' => '', 'state' => null, 'comment' => null, 'custom' => true]] as $i => $item)
                    @php $state = old("items.$i.state", $item['state']); @endphp
                    <fieldset class="check-item">
                        @if ($item['custom'] && $item['label'] === '')
                            <input type="hidden" name="items[{{ $i }}][custom]" value="1">
                            <input class="check-item-label" type="text" name="items[{{ $i }}][label]" value="{{ old("items.$i.label") }}" maxlength="120" placeholder="Autre point (facultatif)" aria-label="Autre point contrôlé">
                        @else
                            <legend>{{ $item['label'] }}</legend>
                            <input type="hidden" name="items[{{ $i }}][label]" value="{{ $item['label'] }}">
                            @if ($item['custom'])<input type="hidden" name="items[{{ $i }}][custom]" value="1">@endif
                        @endif
                        <div class="state-chips" role="radiogroup" aria-label="État">
                            <label class="state-chip"><input type="radio" name="items[{{ $i }}][state]" value="" @checked(! $state)> —</label>
                            @foreach (Report::STATES as $key => $label)
                                <label class="state-chip state-{{ $key }}"><input type="radio" name="items[{{ $i }}][state]" value="{{ $key }}" @checked($state === $key)> {{ $label }}</label>
                            @endforeach
                        </div>
                        <input class="check-item-comment" type="text" name="items[{{ $i }}][comment]" value="{{ old("items.$i.comment", $item['comment']) }}" maxlength="1000" placeholder="Commentaire (facultatif)" aria-label="Commentaire">
                    </fieldset>
                @endforeach
            </div>
            <div class="form-grid" style="margin-top:1rem">
                <x-select name="overall" label="État général" :options="Report::OVERALL" :value="$report->detail('overall')" placeholder="Automatique (selon le point le plus grave)" />
                <x-field name="findings" label="Conclusion (facultatif)" type="textarea" rows="4" :value="$report->findings"
                    placeholder="ex. Couverture globalement saine pour son âge ; les points à reprendre sont localisés côté nord." />
                <x-field name="recommendations" label="Préconisations" type="textarea" rows="5" :value="$report->recommendations"
                    placeholder="ex. Remplacer les tuiles cassées avant l'hiver. Démoussage et traitement hydrofuge à prévoir sous 2 ans." />
            </div>
        @elseif ($kind === 'certificate')
            @php
                $maintenance = (bool) old('maintenance', $report->detail('maintenance'));
                $works = (bool) old('works', $report->detail('works'));
                $checked = old('operations', $report->detail('operations', []));
            @endphp
            <h2 style="margin-top:1.25rem">Ce que certifie le document</h2>
            <div class="choice-row">
                <label class="check"><input type="hidden" name="maintenance" value="0"><input id="cert-maintenance" type="checkbox" name="maintenance" value="1" @checked($maintenance)> <span>Entretien</span></label>
                <label class="check"><input type="hidden" name="works" value="0"><input id="cert-works" type="checkbox" name="works" value="1" @checked($works)> <span>Travaux</span></label>
            </div>
            @error('maintenance')<p class="error">{{ $message }}</p>@enderror

            <fieldset class="cert-part cert-maintenance">
                <legend>Entretien réalisé</legend>
                <div class="check-columns">
                    @foreach ($operations as $operation)
                        <label class="check"><input type="checkbox" name="operations[]" value="{{ $operation }}" @checked(in_array($operation, (array) $checked, true))> <span>{{ $operation }}</span></label>
                    @endforeach
                </div>
                @error('operations')<p class="error">{{ $message }}</p>@enderror
                <div class="form-grid cols-2" style="margin-top:.75rem">
                    <x-field name="operations_other" label="Autres opérations (une par ligne)" type="textarea" rows="2" :value="$report->detail('operations_other')" class="span-2" />
                    <x-select name="next_maintenance" label="Prochain entretien conseillé" :options="Report::NEXT_MAINTENANCE" :value="$report->detail('next_maintenance', 24)" :placeholder="false"
                        hint="Un rappel est ajouté à « Entretiens à proposer »." />
                </div>
            </fieldset>

            <fieldset class="cert-part cert-works">
                <legend>Travaux réalisés</legend>
                <div class="form-grid cols-2">
                    <x-field name="work_done" label="Description des travaux" type="textarea" rows="4" :value="$report->work_done" class="span-2"
                        placeholder="ex. Réfection complète de la couverture en tuiles mécaniques, remplacement des liteaux et de l'écran sous-toiture, zinguerie neuve." />
                    <x-field name="works_start" label="Début des travaux (facultatif)" type="date" :value="$report->detail('works_start')" />
                </div>
            </fieldset>

            <div class="form-grid cols-2" style="margin-top:1rem">
                @if ($quotes->isNotEmpty())
                    <x-select name="quote_ref" label="Devis concerné (facultatif)" :options="$quotes->mapWithKeys(fn ($q) => [$q->id => $q->number.($q->title ? ' · '.\Illuminate\Support\Str::limit($q->title, 40) : '')])->all()" :value="$report->detail('quote_id')" placeholder="Aucun" />
                @endif
                @if ($invoices->isNotEmpty())
                    <x-select name="invoice_ref" label="Facture concernée (facultatif)" :options="$invoices->mapWithKeys(fn ($i) => [$i->id => $i->number.' · '.$i->kindLabel()])->all()" :value="$report->detail('invoice_id')" placeholder="Aucune" />
                @endif
                <x-field name="issued_on" label="Certificat fait le" type="date" :value="$report->detail('issued_on', today()->toDateString())" required />
                <x-field name="findings" label="Observations (facultatif)" type="textarea" rows="3" :value="$report->findings" class="span-2" />
            </div>
        @elseif ($kind === 'reception')
            @php $mode = old('reserves_mode', $report->detail('reserves') ? 'with' : 'none'); @endphp
            <div class="form-grid cols-2" style="margin-top:1rem">
                @if ($quotes->isNotEmpty())
                    <x-select name="quote_ref" label="Devis des travaux" :options="$quotes->mapWithKeys(fn ($q) => [$q->id => $q->number.($q->title ? ' · '.\Illuminate\Support\Str::limit($q->title, 40) : '')])->all()" :value="$report->detail('quote_id')" placeholder="Aucun" />
                @endif
                <x-field name="works_end" label="Fin des travaux (facultatif)" type="date" :value="$report->detail('works_end')" />
                <x-field name="work_done" label="Travaux réceptionnés" type="textarea" rows="4" :value="$report->work_done" required class="span-2"
                    placeholder="ex. Réfection complète de la couverture et de la zinguerie, selon le devis." />
            </div>
            <fieldset class="cert-part">
                <legend>Décision du client</legend>
                <label class="check"><input type="radio" name="reserves_mode" value="none" @checked($mode === 'none')> <span>Réception <strong>sans réserve</strong></span></label>
                <label class="check"><input type="radio" name="reserves_mode" value="with" @checked($mode === 'with')> <span>Réception <strong>avec réserves</strong></span></label>
                <div class="form-grid cols-2" style="margin-top:.75rem">
                    <x-field name="recommendations" label="Réserves (si « avec réserves »)" type="textarea" rows="4" :value="$report->recommendations" class="span-2"
                        placeholder="ex. Une tuile de rive à recaler côté jardin ; nettoyage de la gouttière nord." />
                    <x-field name="reserves_deadline" label="Réserves levées au plus tard le" type="date" :value="$report->detail('reserves_deadline')" />
                </div>
            </fieldset>
            <div class="form-grid" style="margin-top:1rem">
                <x-field name="findings" label="Observations (facultatif)" type="textarea" rows="3" :value="$report->findings" />
            </div>
        @endif

        <div class="action-bar">
            <button class="btn" type="submit"><x-icon name="check" /> {{ $report->exists ? 'Enregistrer' : ($kind === 'reception' ? 'Enregistrer, puis faire signer' : 'Enregistrer et ajouter les photos') }}</button>
            <a class="btn btn-secondary" href="{{ $report->exists ? route('reports.show', $report) : route('clients.show', $client).'#rapports' }}">Annuler</a>
        </div>
    </form>
@endsection
