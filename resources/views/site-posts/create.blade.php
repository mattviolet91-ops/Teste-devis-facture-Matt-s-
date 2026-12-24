@extends('layouts.app', ['title' => 'Publier un chantier sur le site'])

@section('content')
    <div class="page-head">
        <div>
            <h1>Publier un chantier sur le site</h1>
            <p>Photos, travaux, ce que vous avez fait et la ville : la page est préparée, vous la relisez, puis vous l'envoyez sur votre site.</p>
        </div>
        <a class="btn btn-secondary" href="{{ route('site-posts.index') }}"><x-icon name="files" /> Chantiers publiés</a>
    </div>

    @unless ($wordpressReady)
        <div class="alert alert-warning">Votre site n'est pas encore relié : vous pouvez préparer la page, puis le relier dans
            @if (auth()->user()->canOpen('settings.publishing'))<a href="{{ route('settings.publishing') }}">Réglages → Publication sur le site</a>@else Réglages → Publication sur le site @endif pour l'envoyer.</div>
    @endunless

    @if (! $worksite && $worksites->isNotEmpty())
        <form method="GET" action="{{ route('site-posts.create') }}" class="card">
            <h2>Partir d'un chantier de l'application <span class="muted small">(facultatif)</span></h2>
            <p class="muted small">Pour reprendre ses photos et sa ville.</p>
            <div class="post-tools">
                <select name="worksite" aria-label="Chantier" style="flex:1;min-width:12rem">
                    @foreach ($worksites as $item)
                        <option value="{{ $item->id }}">{{ $item->city }} — {{ $item->client?->displayName() }}{{ $item->label ? ' · '.$item->label : '' }}</option>
                    @endforeach
                </select>
                <button class="btn btn-secondary" type="submit">Choisir</button>
            </div>
        </form>
    @endif

    <form method="POST" action="{{ route('site-posts.store') }}" enctype="multipart/form-data" class="card" data-post-form>
        @csrf
        @if ($worksite)
            <input type="hidden" name="worksite_id" value="{{ $worksite->id }}">
            <p class="small" style="margin-top:0">Chantier : <strong>{{ $worksite->client?->displayName() }}</strong> · {{ $worksite->city }}
                · <a href="{{ route('site-posts.create') }}">changer</a></p>
        @endif

        <h2 class="post-step"><span class="post-step-num" aria-hidden="true">1</span> Photos</h2>
        @error('photos')<div class="alert alert-error" role="alert">{{ $message }}</div>@enderror
        @error('photos.*')<div class="alert alert-error" role="alert">{{ $message }}</div>@enderror
        @if ($photos->isNotEmpty())
            <p class="small muted">Touchez les photos à mettre sur la page (la première choisie sera la photo principale).</p>
            <div class="photo-pick-list">
                @foreach ($photos as $photo)
                    <label>
                        <input type="checkbox" name="photo_ids[]" value="{{ $photo->id }}" @checked(in_array($photo->id, (array) old('photo_ids', []))) aria-label="{{ $photo->categoryLabel() }} {{ $loop->iteration }}">
                        <img src="{{ route('photos.file', [$photo, 'mini']) }}" alt="" loading="lazy">
                        <span class="badge post-pick-badge">{{ $photo->categoryLabel() }}</span>
                    </label>
                @endforeach
            </div>
        @endif
        <div class="field" style="margin-top:.75rem">
            <label class="btn {{ $photos->isNotEmpty() ? 'btn-secondary' : '' }} photo-pick" for="post-photos"><x-icon name="camera" /> {{ $photos->isNotEmpty() ? 'Ajouter d\'autres photos' : 'Choisir les photos' }}</label>
            <input id="post-photos" class="visually-hidden" type="file" name="photos[]" accept="image/*" multiple data-post-photos="#post-previews">
            <div class="post-previews" id="post-previews" aria-live="polite"></div>
            <p class="small" data-post-status role="status" aria-live="polite"></p>
            <span class="hint">Galerie ou appareil photo, 12 au plus. Pas de visage, de plaque d'immatriculation ni de numéro de maison visibles.
                Les informations cachées des photos (lieu GPS, appareil) sont retirées.</span>
        </div>

        <h2 class="post-step"><span class="post-step-num" aria-hidden="true">2</span> Travaux</h2>
        <div class="field @error('work_type') has-error @enderror">
            <label for="work_type">Type de travaux</label>
            <input id="work_type" type="text" name="work_type" value="{{ old('work_type') }}" list="work-types" required maxlength="120" placeholder="ex. Démoussage de toiture" autocomplete="off">
            <datalist id="work-types">
                @foreach ($workTypes as $type)<option value="{{ $type }}">@endforeach
            </datalist>
            @error('work_type')<span class="error">{{ $message }}</span>@enderror
        </div>

        <h2 class="post-step"><span class="post-step-num" aria-hidden="true">3</span> Ce que vous avez fait</h2>
        <div class="field @error('notes') has-error @enderror">
            <label for="notes">Vos notes</label>
            <textarea id="notes" name="notes" rows="6" maxlength="5000" placeholder="ex. Toiture couverte de mousse côté nord, nettoyage basse pression, traitement anti-mousse, 2 tuiles cassées remplacées. Chantier fait en une journée.">{{ old('notes') }}</textarea>
            <div class="post-tools">
                <button class="btn btn-secondary btn-sm" type="button" data-dictate-target="notes" hidden><x-icon name="microphone" /> <span data-dictate-label>Dicter</span></button>
            </div>
            <span class="hint">État du toit, travaux, matériaux, durée… Évitez les noms et les adresses : ceux du client sont retirés avant la rédaction.</span>
            <p class="small" data-post-status role="status" aria-live="polite"></p>
            @error('notes')<span class="error">{{ $message }}</span>@enderror
        </div>

        <h2 class="post-step"><span class="post-step-num" aria-hidden="true">4</span> Ville</h2>
        <div class="form-grid cols-2">
            <div class="field @error('city') has-error @enderror">
                <label for="city">Ville du chantier</label>
                <input id="city" type="text" name="city" value="{{ old('city', $worksite?->city) }}" required maxlength="120" autocomplete="off" list="city-options" data-city-input>
                <datalist id="city-options"></datalist>
                @error('city')<span class="error">{{ $message }}</span>@enderror
            </div>
            <div class="field @error('postal_code') has-error @enderror">
                <label for="postal_code">Code postal</label>
                <input id="postal_code" type="text" name="postal_code" value="{{ old('postal_code', $worksite?->postal_code) }}" inputmode="numeric" maxlength="5" pattern="\d{5}" data-postal-input>
                @error('postal_code')<span class="error">{{ $message }}</span>@enderror
            </div>
            <div class="field span-2">
                <button class="btn btn-secondary btn-sm" type="button" data-locate><x-icon name="crosshair" /> Ma position</button>
                <span class="hint">Seule la ville est gardée : jamais l'adresse.</span>
                <p class="small" data-post-status role="status" aria-live="polite"></p>
            </div>
            <div class="field">
                <label for="work_month">Mois des travaux</label>
                <input id="work_month" type="month" name="work_month" value="{{ old('work_month', now()->format('Y-m')) }}">
            </div>
        </div>

        <div class="form-actions">
            <button class="btn" type="submit" data-busy-label="{{ $claudeReady ? 'Rédaction du texte… (jusqu\'à 1 minute)' : 'Enregistrement…' }}">
                <x-icon name="sparkle" /> {{ $claudeReady ? 'Préparer le texte' : 'Continuer' }}
            </button>
        </div>
        @if ($claudeReady)
            <p class="small muted" style="margin-bottom:0">Le texte est rédigé par l'IA (environ 3 à 5 centimes) à partir de vos notes, sans le nom du client ni son adresse. Rien n'est envoyé sur votre site à cette étape.</p>
        @endif
    </form>

    <script src="{{ asset('js/site-post.js') }}?v={{ filemtime(public_path('js/site-post.js')) }}" defer></script>
@endsection
