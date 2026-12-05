@php
    $appointment = in_array(old('kind', $intervention->kind), ['rdv', 'rappel'], true);
    $noun = match (old('kind', $intervention->kind)) { 'rdv' => 'le rendez-vous', 'rappel' => 'le rappel', 'absence' => 'l\'absence', default => 'l\'intervention' };
    $heading = $intervention->exists ? 'Modifier '.$noun : 'Ajouter au planning';
@endphp
@extends('layouts.app', ['title' => $heading])

@section('content')
    <div class="page-head">
        <h1>{{ $heading }}</h1>
    </div>

    @if ($errors->any())
        <div class="alert alert-error" role="alert"><ul class="error-list">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
    @endif

    <form method="POST" action="{{ $intervention->exists ? route('planning.update', $intervention) : route('planning.store') }}" data-offline="Planning" data-planning-form>
        @csrf
        @if ($intervention->exists) @method('PUT') @endif
        <div class="card">
            <div class="chips chips-wrap" role="radiogroup" aria-label="Type" style="margin-bottom:1rem">
                @foreach (\App\Models\Intervention::KINDS as $key => $label)
                    <label class="chip chip-radio"><input type="radio" name="kind" value="{{ $key }}" @checked(old('kind', $intervention->kind) === $key) data-planning-kind>
                        <x-icon :name="match ($key) { 'rdv' => 'calendar', 'rappel' => 'bell', 'absence' => 'moon', default => 'hard-hat' }" /> {{ $label }}</label>
                @endforeach
            </div>
            <p class="small muted" data-kind-only="rappel" style="margin:-.5rem 0 1rem">Une tâche à une date et une heure (ex. « Rappeler M. Martin ») : une notification arrive sur le téléphone à l'heure prévue.</p>
            <p class="small muted" data-kind-only="absence" style="margin:-.5rem 0 1rem">Congés, formation, maladie… : la personne apparaît absente dans l'agenda et la vue Équipe, et l'application prévient si un rendez-vous tombe pendant son absence.</p>

            @if ($assignees->count() > 1)
                <div class="field" style="margin-bottom:1rem">
                    <label for="user_id">Pour qui *</label>
                    <select id="user_id" name="user_id" required>
                        @foreach ($assignees as $person)
                            <option value="{{ $person->id }}" @selected((int) old('user_id', $intervention->user_id ?? auth()->id()) === $person->id)>{{ $person->id === auth()->id() ? 'Moi' : $person->name }}{{ $person->isAdmin() ? '' : ' (commercial)' }}</option>
                        @endforeach
                    </select>
                    <span class="hint">Il apparaît dans son agenda et il reçoit les notifications sur son téléphone. Vous les recevez aussi.</span>
                </div>
                <fieldset class="field participants" data-kind-only="chantier rdv" style="margin:0 0 1rem">
                    <legend>Avec <span class="muted small">(facultatif)</span></legend>
                    <input type="hidden" name="participants_form" value="1">
                    <div class="choice-row">
                        @foreach ($assignees as $person)
                            <label class="check" data-participant="{{ $person->id }}"><input type="checkbox" name="participants[]" value="{{ $person->id }}" @checked(in_array($person->id, $participantIds, true))>
                                <span>{{ $person->id === auth()->id() ? 'Moi' : $person->name }}</span></label>
                        @endforeach
                    </div>
                    <span class="hint">Les personnes cochées ont aussi le rendez-vous dans leur agenda et sont prévenues. Un commercial ajouté le voit, sans pouvoir le modifier.</span>
                </fieldset>
            @endif

            <div class="form-grid cols-2">
                <div class="field span-2 @error('client_id') has-error @enderror" data-kind-only="chantier rdv rappel">
                    <label for="client_id">Client <span data-kind-only="chantier">*</span><span data-kind-only="rdv rappel" class="muted small">(facultatif)</span></label>
                    <div class="client-search">
                        <input type="search" placeholder="Rechercher : nom, téléphone, ville…" aria-label="Rechercher un client" autocomplete="off" data-client-search>
                        <div class="client-search-results" data-client-results hidden></div>
                    </div>
                    <select id="client_id" name="client_id" data-planning-client>
                        <option value="">{{ $appointment ? 'Aucun client (fournisseur, comptable…)' : 'Choisir un client…' }}</option>
                        @foreach ($clients as $client)
                            <option value="{{ $client->id }}" @selected((string) old('client_id', $intervention->client_id) === (string) $client->id)
                                data-search="{{ \App\Support\Search::index([$client->displayName(), $client->company_name, $client->first_name, $client->last_name, $client->email, $client->city, preg_replace('/\D/', '', (string) $client->phone)]) }}">{{ $client->displayName() }}{{ $client->city ? ' — '.$client->city : '' }}</option>
                        @endforeach
                    </select>
                    @error('client_id')<span class="error">{{ $message }}</span>@enderror
                    <span class="hint">Nouveau prospect ? <a href="{{ route('clients.create') }}">Créez d'abord sa fiche</a>.</span>
                </div>
                {{-- Listes remplies selon le client choisi (planning.js) : seulement ses adresses, chantiers, devis et factures. --}}
                <div class="field span-2 form-grid cols-2" data-kind-only="chantier rdv" style="margin:0">
                <div class="field @error('worksite_id') has-error @enderror">
                    <label for="worksite_id">Adresse du chantier</label>
                    <select id="worksite_id" name="worksite_id" data-planning-worksite data-selected="{{ old('worksite_id', $intervention->worksite_id) }}"><option value="">Adresse du client</option></select>
                    @error('worksite_id')<span class="error">{{ $message }}</span>@enderror
                </div>
                <div class="field @error('project_id') has-error @enderror">
                    <label for="project_id">Chantier</label>
                    <select id="project_id" name="project_id" data-planning-project data-selected="{{ old('project_id', $intervention->project_id) }}"><option value="">—</option></select>
                    <span class="hint">Regroupe les devis et factures d'un même chantier.</span>
                    @error('project_id')<span class="error">{{ $message }}</span>@enderror
                </div>
                <div class="field @error('quote_id') has-error @enderror">
                    <label for="quote_id">Devis</label>
                    <select id="quote_id" name="quote_id" data-planning-quote data-selected="{{ old('quote_id', $intervention->quote_id) }}"><option value="">—</option></select>
                    @error('quote_id')<span class="error">{{ $message }}</span>@enderror
                </div>
                @if ($canSeeInvoices)
                    <div class="field @error('invoice_id') has-error @enderror">
                        <label for="invoice_id">Facture</label>
                        <select id="invoice_id" name="invoice_id" data-planning-invoice data-selected="{{ old('invoice_id', $intervention->invoice_id) }}"><option value="">—</option></select>
                        @error('invoice_id')<span class="error">{{ $message }}</span>@enderror
                    </div>
                @endif
                <x-field name="location" label="Lieu (si autre que le chantier)" :value="$intervention->location" class="span-2" placeholder="ex. Point P Massy, ou adresse d'un prospect" />
                </div>

                <div class="field span-2 @error('title') has-error @enderror">
                    <label for="title">Objet *</label>
                    <input id="title" type="text" name="title" value="{{ old('title', $intervention->title) }}" required maxlength="200" list="appointment-titles" placeholder="ex. Démoussage et traitement hydrofuge">
                    <datalist id="appointment-titles">
                        @foreach (\App\Models\Intervention::APPOINTMENT_TITLES as $title)<option value="{{ $title }}">@endforeach
                    </datalist>
                    <datalist id="absence-reasons">
                        @foreach (\App\Models\Intervention::ABSENCE_REASONS as $reason)<option value="{{ $reason }}">@endforeach
                    </datalist>
                    @error('title')<span class="error">{{ $message }}</span>@enderror
                </div>

                <x-field name="starts_on" label="Date" type="date" :value="$intervention->starts_on?->toDateString()" required />
                <div data-kind-only="chantier rdv rappel">
                    <x-field name="start_time" label="Heure" type="time" :value="$intervention->start_time" />
                </div>
                <div data-kind-only="rdv">
                    <x-field name="end_time" label="Heure de fin" type="time" :value="$intervention->end_time" hint="Vide = 1 heure." />
                </div>
                <div data-kind-only="chantier absence">
                    <x-field name="ends_on" label="Fin (si plusieurs jours)" type="date" :value="$intervention->exists && $intervention->days() > 1 ? $intervention->ends_on->toDateString() : ''" />
                </div>
                @if ($intervention->exists)
                    <x-select name="status" label="Statut" :options="\App\Models\Intervention::STATUSES" :value="$intervention->status" :placeholder="false" />
                @endif
                <div class="field span-2 form-grid cols-2" data-kind-only="chantier rdv" style="margin:0">
                <x-select name="remind_days" label="Me rappeler" :options="\App\Models\Intervention::REMINDERS" :value="$intervention->remind_days ?? 1" :placeholder="false"
                    hint="Notification sur votre téléphone le matin, à 9 h." />
                <label class="check" style="align-self:end">
                    <input type="checkbox" name="remind_client" value="1" @checked(old('remind_client', $intervention->remind_client))>
                    <span>Envoyer aussi un rappel au client par email<br><span class="muted small">Si le client a une adresse email.</span></span>
                </label>
                </div>
                <x-field name="notes" label="Notes (matériel, accès, code portail…)" type="textarea" rows="3" :value="$intervention->notes" class="span-2" />
            </div>
        </div>
        <div class="form-actions sticky-actions">
            @error('conflict')
                <label class="check conflict-confirm"><input type="checkbox" name="confirm_conflict" value="1"> <span>Enregistrer quand même</span></label>
            @enderror
            <button class="btn" type="submit">Enregistrer</button>
            <a class="btn btn-secondary" href="{{ $intervention->exists ? route('planning.show', $intervention) : route('planning.index') }}">Annuler</a>
        </div>
    </form>

    <script type="application/json" id="planning-worksites">@json($links)</script>
    <script src="{{ asset('js/planning.js') }}?v={{ filemtime(public_path('js/planning.js')) }}" defer></script>
@endsection
