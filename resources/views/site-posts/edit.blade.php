@extends('layouts.app', ['title' => 'Chantier pour le site'])

@section('content')
    @php
        $images = $post->imageList();
        $editUrl = $post->editUrl($siteUrl);
    @endphp
    <div class="page-head">
        <div>
            <h1>{{ $post->title ?: $post->defaultTitle() }}</h1>
            <p><span class="badge {{ $post->statusBadge() }}">{{ $post->statusLabel() }}</span>
                @if ($post->worksite?->client) · <a href="{{ route('clients.show', $post->worksite->client) }}#chantier-{{ $post->worksite->id }}">{{ $post->worksite->client->displayName() }}</a>@endif</p>
        </div>
        <a class="btn btn-secondary" href="{{ route('site-posts.index') }}"><x-icon name="files" /> Chantiers publiés</a>
    </div>

    @if (session('error'))
        <div class="alert alert-error" role="alert">{{ session('error') }}</div>
    @endif

    <div class="card">
        <h2>Sur votre site</h2>
        @if (! $post->isOnSite())
            <p class="small muted" style="margin-top:0">Pas encore envoyé. Relisez le texte ci-dessous puis touchez « Envoyer en brouillon sur le site » : la page arrive en brouillon, invisible des visiteurs, jusqu'à « Mettre en ligne ».</p>
        @else
            <p class="small" style="margin-top:0">{{ $post->statusLabel() }}{{ $post->sent_at ? ' · dernier envoi le '.$post->sent_at->format('d/m/Y à H:i') : '' }}.</p>
            <div class="post-tools">
                @if ($post->isOnline() && $post->wp_link)
                    <a class="btn btn-secondary" href="{{ $post->wp_link }}" target="_blank" rel="noopener"><x-icon name="external" /> Voir la page</a>
                @elseif ($editUrl)
                    <a class="btn btn-secondary" href="{{ $editUrl }}" target="_blank" rel="noopener"><x-icon name="external" /> Voir le brouillon dans WordPress</a>
                @endif
                @if (! $post->isOnline())
                    <form method="POST" action="{{ route('site-posts.publish', $post) }}" data-confirm="La page sera visible par tout le monde sur votre site. Mettre en ligne ?">
                        @csrf
                        <button class="btn" type="submit"><x-icon name="globe" /> Mettre en ligne</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('site-posts.unpublish', $post) }}" data-confirm="La page ne sera plus visible sur votre site (elle reste en brouillon dans WordPress). Retirer du site ?">
                        @csrf
                        <button class="btn btn-secondary" type="submit"><x-icon name="eye" /> Retirer du site</button>
                    </form>
                @endif
            </div>
        @endif
        @unless ($wordpressReady)
            <p class="small" style="margin-bottom:0">Votre site n'est pas encore relié :
                @if (auth()->user()->canOpen('settings.publishing'))<a href="{{ route('settings.publishing') }}">Réglages → Publication sur le site</a>@else Réglages → Publication sur le site @endif.</p>
        @endunless
    </div>

    <form method="POST" action="{{ route('site-posts.update', $post) }}" enctype="multipart/form-data" class="card" data-post-form>
        @csrf
        @method('PUT')
        <h2>Texte de la page</h2>
        <p class="small muted" style="margin-top:0">Relisez et corrigez librement : rien ne part sur le site sans votre accord. Vérifiez qu'aucun nom ni adresse n'apparaît.</p>

        <x-field name="title" label="Titre" :value="$post->title ?: $post->defaultTitle()" maxlength="200" hint="Les travaux, la ville et le mois : ce que les gens cherchent sur Google." />

        @foreach ($sections as $i => $section)
            <div class="post-section">
                <x-field :name="'sections.'.$i.'.heading'" :label="'Intertitre '.($i + 1)" :value="$section['heading']" maxlength="200" />
                <div class="field">
                    <label for="sections-{{ $i }}-text">Paragraphe {{ $i + 1 }}</label>
                    <textarea id="sections-{{ $i }}-text" name="sections[{{ $i }}][text]" rows="6" maxlength="4000">{{ old('sections.'.$i.'.text', $section['text']) }}</textarea>
                </div>
            </div>
        @endforeach
        <x-field name="excerpt" label="Description pour Google" type="textarea" :value="$post->excerpt" maxlength="300" rows="4" hint="Une phrase de 140 à 160 caractères, affichée sous le titre dans les résultats de recherche." />

        <h2 style="margin-top:1.5rem">Photos</h2>
        @error('photos')<div class="alert alert-error" role="alert">{{ $message }}</div>@enderror
        @error('photos.*')<div class="alert alert-error" role="alert">{{ $message }}</div>@enderror
        @if ($images)
            <div class="post-images">
                @foreach ($images as $index => $image)
                    <figure class="post-image">
                        <a href="{{ route('site-posts.image', [$post, $index, 'photo']) }}" target="_blank" rel="noopener"><img src="{{ route('site-posts.image', [$post, $index, 'mini']) }}" alt="Photo {{ $index + 1 }}" loading="lazy"></a>
                        <figcaption>
                            <label class="check"><input type="checkbox" name="keep[]" value="{{ $index }}" checked> <span>Garder</span></label>
                            <label class="check"><input type="radio" name="main" value="{{ $index }}" @checked($index === 0)> <span>Photo principale</span></label>
                        </figcaption>
                    </figure>
                @endforeach
            </div>
        @else
            <p class="small muted">Aucune photo : ajoutez-en au moins une.</p>
        @endif
        <div class="field" style="margin-top:.75rem">
            <label class="btn btn-secondary photo-pick" for="post-photos"><x-icon name="camera" /> Ajouter des photos</label>
            <input id="post-photos" class="visually-hidden" type="file" name="photos[]" accept="image/*" multiple data-post-photos="#post-previews">
            <div class="post-previews" id="post-previews" aria-live="polite"></div>
            <p class="small" data-post-status role="status" aria-live="polite"></p>
            <span class="hint">Pas de visage, de plaque d'immatriculation ni de numéro de maison visibles.</span>
        </div>

        <details class="post-details" @if ($errors->hasAny(['work_type', 'city', 'postal_code', 'notes'])) open @endif>
            <summary>Travaux, ville et notes</summary>
            <div class="form-grid cols-2" style="margin-top:.75rem">
                <div class="field span-2 @error('work_type') has-error @enderror">
                    <label for="work_type">Type de travaux</label>
                    <input id="work_type" type="text" name="work_type" value="{{ old('work_type', $post->work_type) }}" list="work-types" required maxlength="120" autocomplete="off">
                    <datalist id="work-types">
                        @foreach ($workTypes as $type)<option value="{{ $type }}">@endforeach
                    </datalist>
                    @error('work_type')<span class="error">{{ $message }}</span>@enderror
                </div>
                <div class="field @error('city') has-error @enderror">
                    <label for="city">Ville du chantier</label>
                    <input id="city" type="text" name="city" value="{{ old('city', $post->city) }}" required maxlength="120" autocomplete="off" list="city-options" data-city-input>
                    <datalist id="city-options"></datalist>
                    @error('city')<span class="error">{{ $message }}</span>@enderror
                </div>
                <div class="field @error('postal_code') has-error @enderror">
                    <label for="postal_code">Code postal</label>
                    <input id="postal_code" type="text" name="postal_code" value="{{ old('postal_code', $post->postal_code) }}" inputmode="numeric" maxlength="5" pattern="\d{5}" data-postal-input>
                    @error('postal_code')<span class="error">{{ $message }}</span>@enderror
                </div>
                <div class="field">
                    <label for="work_month">Mois des travaux</label>
                    <input id="work_month" type="month" name="work_month" value="{{ old('work_month', $post->work_month?->format('Y-m')) }}">
                </div>
                <div class="field span-2 @error('notes') has-error @enderror">
                    <label for="notes">Vos notes (pour l'IA)</label>
                    <textarea id="notes" name="notes" rows="5" maxlength="5000">{{ old('notes', $post->notes) }}</textarea>
                    <div class="post-tools">
                        <button class="btn btn-secondary btn-sm" type="button" data-dictate-target="notes" hidden><x-icon name="microphone" /> <span data-dictate-label>Dicter</span></button>
                    </div>
                    <p class="small" data-post-status role="status" aria-live="polite"></p>
                    @error('notes')<span class="error">{{ $message }}</span>@enderror
                </div>
            </div>
        </details>

        <div class="form-actions" style="flex-wrap:wrap">
            <button class="btn btn-secondary" type="submit" data-busy-label="Enregistrement…">Enregistrer</button>
            @if ($claudeReady)
                <button class="btn btn-secondary" type="submit" formaction="{{ route('site-posts.update', [$post, 'then' => 'write']) }}"
                    data-busy-label="Rédaction… (jusqu'à 1 minute)" @if ($post->hasText()) data-confirm-text="Le texte actuel sera remplacé par un nouveau texte rédigé par l'IA (environ 3 à 5 centimes). Continuer ?" @endif>
                    <x-icon name="sparkle" /> {{ $post->hasText() ? 'Rédiger à nouveau' : 'Rédiger le texte' }}
                </button>
            @endif
            @if ($wordpressReady)
                <button class="btn" type="submit" formaction="{{ route('site-posts.update', [$post, 'then' => 'send']) }}" data-busy-label="Envoi des photos et du texte…">
                    <x-icon name="upload" /> {{ $post->isOnSite() ? 'Envoyer les modifications' : 'Envoyer en brouillon sur le site' }}
                </button>
            @endif
        </div>
        @if ((float) $post->ai_cost > 0)
            <p class="small muted" style="margin-bottom:0">Rédaction par l'IA : {{ number_format((float) $post->ai_cost, 2, ',', ' ') }} $ au total pour ce chantier.</p>
        @endif
    </form>

    @unless ($post->isOnline())
        <form method="POST" action="{{ route('site-posts.destroy', $post) }}" class="card" data-confirm="Supprimer ce chantier de l'application ?{{ $post->isOnSite() ? ' Le brouillon reste dans WordPress.' : '' }}">
            @csrf
            @method('DELETE')
            <button class="link-danger" type="submit" style="margin:0">Supprimer de l'application</button>
            @if ($post->isOnSite())<span class="small muted"> (le brouillon reste dans WordPress, où vous pouvez le mettre à la corbeille)</span>@endif
        </form>
    @endunless

    <script src="{{ asset('js/site-post.js') }}?v={{ filemtime(public_path('js/site-post.js')) }}" defer></script>
@endsection
