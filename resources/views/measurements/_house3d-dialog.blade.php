{{--
    Maison en 3D : dessinée dans le téléphone d'après les dimensions du métré (modèle de toiture, mesure
    automatique ou saisie ici), avec ses portes et fenêtres. Page du métré : $house, $openingRows,
    $surfaceRows et $saveUrl (dimensions gardées sans toucher au métré). Formulaire : tout est lu dans la page.
--}}
@php
    $colorsUrl = $colorsUrl ?? null;
    $coverings = app(\App\Support\MaterialLibrary::class)->coverings3d();
@endphp
<dialog class="sheet sheet-tall h3d-sheet" id="house3d-dialog" aria-labelledby="house3d-title" data-house3d
    @isset($house) data-house="{{ json_encode($house) }}" @endisset
    @isset($openingRows) data-openings="{{ json_encode($openingRows) }}" data-surfaces="{{ json_encode($surfaceRows ?? []) }}" @endisset
    @isset($saveUrl) data-save-url="{{ $saveUrl }}" @endisset
    data-coverings="{{ json_encode($coverings) }}" @isset($covering) data-covering="{{ $covering }}" @endisset>
    @isset($saveUrl) @csrf @endisset
    <div class="card-head">
        <h2 id="house3d-title">Maison en 3D</h2>
        <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
    </div>
    <div class="h3d-view" data-h3d-view>
        <canvas data-h3d-canvas role="img" aria-label="Maison en 3D : tournez-la d'un doigt"></canvas>
        <canvas class="h3d-overlay" data-h3d-overlay aria-hidden="true"></canvas>
        <p class="h3d-empty" data-h3d-empty hidden></p>
    </div>
    <p class="small h3d-info" data-h3d-info aria-live="polite"></p>
    <p class="small muted h3d-notes" data-h3d-notes hidden></p>
    <div class="btn-row h3d-tools">
        <label class="check small"><input type="checkbox" data-h3d-cotes checked> <span>Cotes</span></label>
        <button type="button" class="btn btn-secondary btn-sm" data-h3d-reset><x-icon name="refresh" /> Vue de départ</button>
        <button type="button" class="btn btn-secondary btn-sm" data-h3d-download><x-icon name="download" /> Image</button>
        @if ($colorsUrl)
            <a class="btn btn-sm" href="{{ $colorsUrl }}" data-h3d-colors><x-icon name="palette" /> Mettre en couleurs</a>
        @endif
    </div>
    <p class="small muted">Tournez la maison d'un doigt, zoomez à deux doigts ; double toucher : vue de départ. Les portes et fenêtres du métré sont placées à des endroits types.
        @unless ($colorsUrl) Pour la mettre en couleurs (nuancier Unikalo), enregistrez le métré avec son client. @endunless</p>
    <details class="h3d-dims" data-h3d-dims>
        <summary>Dimensions de la maison</summary>
        @include('measurements._house3d-fields')
        <p class="alert alert-error small" data-h3d-problems role="alert" hidden></p>
        <div class="btn-row"><button type="button" class="btn btn-sm" data-h3d-apply><x-icon name="cube" /> Voir la maison</button></div>
        <p class="small muted">{{ isset($saveUrl) ? 'Gardées avec le métré.' : 'Gardées en enregistrant le métré.' }} Les surfaces et les quantités du métré ne changent pas.</p>
    </details>
</dialog>
