{{-- Tri de la liste : une pastille par tri ; celle du tri en cours inverse l'ordre. Le tri est gardé pour la session. --}}
<div class="chips" role="group" aria-label="Trier">
    @foreach ($sort->options as $key => $option)
        <a class="chip {{ $sort->key === $key ? 'is-active' : '' }}" href="{{ route($route, array_filter(['status' => $filters['status'], 'q' => $filters['q'] ?? null] + $sort->params($key))) }}" @if ($sort->key === $key) aria-current="true" @endif>{{ $sort->label($key) }}</a>
    @endforeach
</div>
<p class="small muted sort-hint">Trié : {{ $sort->description() }} · touchez de nouveau pour inverser.</p>
