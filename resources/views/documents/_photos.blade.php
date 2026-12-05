{{-- Photos en annexe du PDF d'un devis ou d'une facture. Attend : $document, $route (nom de route de sélection). --}}
@php
    $isQuote = $document instanceof \App\Models\Quote;
    $isReport = $document instanceof \App\Models\Report;
    $uploadRoute = $isReport ? 'reports.photos.upload' : ($isQuote ? 'quotes.photos.upload' : 'invoices.photos.upload');
    $available = \App\Models\Photo::query()->where('client_id', $document->client_id)
        ->when($document->worksite_id, fn ($q) => $q->where(fn ($w) => $w->where('worksite_id', $document->worksite_id)->orWhereNull('worksite_id')))
        ->latest('id')->get();
    $chosen = $document->photos->pluck('id')->all();
    // Simulation de couleur sur une photo : depuis un devis modifiable, elle rejoint son PDF.
    $simulate = fn ($photo) => route('photos.simulate', $isQuote && $document->photosEditable() ? ['photo' => $photo, 'devis' => $document->id] : ['photo' => $photo]);
@endphp
@if ($document->photosEditable())
    <details class="card fold" id="photos" data-fold open @if ($inEditor ?? false) data-editor-photos @endif>
        <summary class="card-head">
            <h2><x-icon name="camera" class="card-title-icon" /> Photos dans le PDF</h2>
            <span class="muted small">{{ count($chosen) }} photo(s) en annexe <x-icon name="chevron-down" class="fold-chevron" /></span>
        </summary>
        @if ($inEditor ?? false)
            <p class="alert alert-info small" data-editor-photos-warning hidden role="alert">Vous avez des modifications non enregistrées : appuyez d'abord sur « Enregistrer le brouillon », puis ajoutez les photos.</p>
        @endif
        <p class="small muted" style="margin-top:0">Astuce : les photos « Avant » et « Après » (ou « Problème » et « Réparation ») sont présentées côte à côte dans le PDF, dans l'ordre.</p>
        @error('photos')<div class="alert alert-error">{{ $message }}</div>@enderror
        @error('photos.*')<div class="alert alert-error">{{ $message }}</div>@enderror

        <form method="POST" action="{{ route($uploadRoute, $document) }}" enctype="multipart/form-data" data-photo-upload>
            @csrf
            <div class="form-grid cols-2">
                <div class="field">
                    <label for="doc-photo-category">Catégorie</label>
                    <select id="doc-photo-category" name="category">
                        @foreach (\App\Models\Photo::CATEGORIES as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="doc-photo-caption">Légende (facultatif)</label>
                    <input id="doc-photo-caption" type="text" name="caption" maxlength="255" placeholder="ex. Faîtage côté rue">
                </div>
                <div class="field span-2">
                    <label class="btn photo-pick" for="doc-photo-files"><x-icon name="camera" /> Prendre ou ajouter des photos</label>
                    <input id="doc-photo-files" class="visually-hidden" type="file" name="photos[]" accept="image/*" multiple data-photo-input>
                    @if ($isQuote)
                        {{-- Photo prise et colorée tout de suite : la photo et sa simulation vont dans le PDF, côte à côte. --}}
                        <a class="btn btn-secondary photo-pick" href="{{ route('photos.simulator', ['devis' => $document->id]) }}"><x-icon name="palette" /> Simulation couleur</a>
                    @endif
                </div>
            </div>
            <p class="small" data-photo-status role="status" aria-live="polite"></p>
            <noscript><button class="btn" type="submit">Envoyer</button></noscript>
        </form>

        @if ($available->isNotEmpty())
            <form method="POST" action="{{ route($route, $document) }}" style="margin-top:.75rem">
                @csrf
                <p class="small muted" style="margin:0 0 .5rem">Cochez les photos à imprimer en fin de PDF :</p>
                <div class="photo-pick-list">
                    @foreach ($available as $photo)
                        <div class="photo-pick-item">
                            <label title="{{ $photo->caption ?: $photo->categoryLabel() }}">
                                <input type="checkbox" name="photos[]" value="{{ $photo->id }}" @checked(in_array($photo->id, $chosen, true))>
                                <img src="{{ route('photos.file', [$photo, 'mini']) }}" alt="{{ $photo->caption ?: $photo->categoryLabel() }}" loading="lazy">
                            </label>
                            @if ($photo->category !== 'simulation')
                                <a class="photo-sim photo-sim-sm" href="{{ $simulate($photo) }}" title="Simuler une couleur sur cette photo"><x-icon name="palette" /><span class="visually-hidden">Simuler une couleur</span></a>
                            @endif
                        </div>
                    @endforeach
                </div>
                <div class="form-actions"><button class="btn btn-secondary" type="submit">Enregistrer la sélection</button></div>
            </form>
        @endif
        @if (! $document->isDraft())
            <p class="small muted">{{ $isReport ? 'Le rapport (PDF et lien client) est toujours à jour avec les photos cochées.' : ($isQuote ? 'Le PDF envoyé au client est mis à jour avec les photos.' : 'Le PDF et le lien du client sont mis à jour avec les photos. Les montants ne changent pas, et la version précédente du PDF reste archivée.') }}</p>
        @endif
    </details>
    <script src="{{ asset('js/photos.js') }}?v={{ filemtime(public_path('js/photos.js')) }}" defer></script>
@elseif ($document->photos->isNotEmpty())
    <div class="card">
        <h2>Photos dans le PDF</h2>
        <div class="photo-strip">
            @foreach ($document->photos as $photo)
                <span class="photo-strip-item">
                    <img src="{{ route('photos.file', [$photo, 'mini']) }}" alt="{{ $photo->caption ?: $photo->categoryLabel() }}" loading="lazy">
                    @if ($photo->category !== 'simulation')
                        <a class="photo-sim photo-sim-sm" href="{{ $simulate($photo) }}" title="Simuler une couleur sur cette photo"><x-icon name="palette" /><span class="visually-hidden">Simuler une couleur</span></a>
                    @endif
                </span>
            @endforeach
        </div>
    </div>
@endif
