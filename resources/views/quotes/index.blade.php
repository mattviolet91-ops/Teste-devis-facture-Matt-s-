@extends('layouts.app', ['title' => 'Devis'])

@php use App\Support\Money; @endphp

@section('content')
    @include('documents._switch', ['current' => 'quotes'])
    <div class="page-head">
        <h1>Devis</h1>
        <div class="action-bar" style="margin:0">
            <a class="btn" href="{{ route('quotes.create') }}"><x-icon name="plus" /> Nouveau devis</a>
            <a class="btn btn-secondary" href="{{ route('quotes.express') }}"><x-icon name="lightning" /> Devis express</a>
        </div>
    </div>

    <form method="GET" action="{{ route('quotes.index') }}" class="card filters">
        <label class="search-field" for="q">
            <x-icon name="search" /><span class="visually-hidden">Rechercher un devis</span>
            <input id="q" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="N° de devis, client, objet, adresse…" autocomplete="off">
        </label>
        <input type="hidden" name="status" value="{{ $filters['status'] }}">
        <input type="hidden" name="tri" value="{{ $sort->key }}">
        <input type="hidden" name="sens" value="{{ $sort->dir }}">
        <div class="chips" role="group" aria-label="Statut">
            @foreach (\App\Http\Controllers\QuoteController::FILTERS as $key => $label)
                <a class="chip {{ $filters['status'] === $key ? 'is-active' : '' }}" href="{{ route('quotes.index', array_filter(['status' => $key, 'q' => $filters['q'] ?? null] + $sort->current())) }}">{{ $label }}</a>
            @endforeach
        </div>
        @include('documents._sort', ['route' => 'quotes.index'])
    </form>

    @if ($quotes->isEmpty())
        <div class="card empty">
            <x-icon name="quote" />
            <h2>Aucun devis</h2>
            <p><a class="btn" href="{{ route('quotes.create') }}">Créer un devis</a></p>
        </div>
    @else
        <ul class="list">
            @foreach ($quotes as $quote)
                <li class="swipe" @if ($quote->awaitsAnswer()) data-swipe @endif>
                    @if ($quote->awaitsAnswer())
                        <div class="swipe-actions"><a class="swipe-action" href="{{ route('emails.create', ['devis' => $quote->id, 'relance' => 1]) }}" tabindex="-1"><x-icon name="bell" /> Relancer</a></div>
                    @endif
                    <a class="list-item swipe-content" href="{{ route('quotes.show', $quote) }}">
                        <x-avatar :client="$quote->client" />
                        <span class="list-main">
                            <strong>{{ $quote->client?->displayName() ?? 'Sans client' }}</strong>
                            <span class="muted small">{{ $quote->displayNumber() }} · {{ $quote->title ?: 'Sans objet' }} · {{ ($quote->issue_date ?? $quote->updated_at)->format('d/m/Y') }}</span>
                            @if (isset($proposals[$quote->id]))<span class="badge badge-info list-badge">Proposition {{ $proposals[$quote->id]['letter'] }}/{{ $proposals[$quote->id]['count'] }}{{ $quote->proposal_label ? ' · '.$quote->proposal_label : '' }}</span>@endif
                            @if (auth()->user()->isAdmin() && $quote->creator && ! $quote->creator->isAdmin())<span class="badge list-badge">{{ $quote->creator->name }}</span>@endif
                            @if ($sort->key === 'validite' && $quote->valid_until)<span class="badge list-badge">Valable jusqu'au {{ $quote->valid_until->format('d/m/Y') }}</span>@endif
                        </span>
                        <span class="list-meta">
                            <strong class="amount">{{ Money::format($quote->total_ttc) }}</strong>
                            @include('quotes._status')
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
        {{ $quotes->links('components.pagination') }}
    @endif
@endsection
