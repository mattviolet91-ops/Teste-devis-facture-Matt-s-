{{-- Devis : métré relié et surfaces en annexe du PDF (sans prix). Attend : $quote. --}}
@php
    $measurements = \App\Models\Measurement::query()->visibleTo(auth()->user())
        ->where('client_id', $quote->client_id)->latest('id')->get(['id', 'title', 'client_id', 'created_by', 'updated_at']);
    $linked = $quote->measurement_id ? $measurements->firstWhere('id', $quote->measurement_id) : null;
@endphp
@if ($quote->photosEditable() && ($measurements->isNotEmpty() || $quote->measurement_id))
    <details class="card fold" id="metre" data-fold @if ($quote->measurement_annex) open @endif>
        <summary class="card-head">
            <h2><x-icon name="ruler" class="card-title-icon" /> Métré</h2>
            <span class="muted small">{{ $quote->measurement_annex ? 'surfaces en annexe du PDF' : ($linked ? 'relié, pas dans le PDF' : 'aucun') }} <x-icon name="chevron-down" class="fold-chevron" /></span>
        </summary>
        <form method="POST" action="{{ route('quotes.measurement', $quote) }}">
            @csrf
            @method('PUT')
            <div class="field">
                <label for="quote-measurement">Métré du chantier</label>
                <select id="quote-measurement" name="measurement_id">
                    <option value="">Aucun</option>
                    @foreach ($measurements as $m)
                        <option value="{{ $m->id }}" @selected((int) $quote->measurement_id === $m->id)>{{ $m->title }} ({{ $m->updated_at->format('d/m/Y') }})</option>
                    @endforeach
                </select>
            </div>
            <label class="check" style="margin:.75rem 0"><input type="checkbox" name="measurement_annex" value="1" @checked($quote->measurement_annex)> <span>Imprimer les surfaces et les longueurs mesurées en annexe du PDF (sans prix)</span></label>
            <div class="form-actions">
                <button class="btn btn-secondary" type="submit">Enregistrer</button>
                @if ($linked)<a class="btn btn-secondary" href="{{ route('measurements.show', $linked) }}"><x-icon name="ruler" /> Voir le métré</a>@endif
            </div>
        </form>
        @unless ($quote->isDraft())
            <p class="small muted">Le PDF envoyé au client est mis à jour.</p>
        @endunless
    </details>
@elseif ($quote->measurement_id && ($linked = \App\Models\Measurement::query()->visibleTo(auth()->user())->find($quote->measurement_id)))
    <div class="card">
        <p style="margin:0"><x-icon name="ruler" /> Métré : <a href="{{ route('measurements.show', $linked) }}">{{ $linked->title }}</a>{{ $quote->measurement_annex ? ' — surfaces en annexe du PDF' : '' }}</p>
    </div>
@endif
