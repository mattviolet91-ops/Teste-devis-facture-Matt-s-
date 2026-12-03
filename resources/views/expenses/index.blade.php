@extends('layouts.app', ['title' => 'Frais par chantier'])

@php
    use App\Support\Money;
    // Montants TTC (ce qui est réellement encaissé et payé) ; sans TVA, HT = TTC.
    $ttc = app(\App\Services\Settings::class)->get('vat.regime') === 'assujetti' || $jobs->contains(fn ($job) => ! $job['franchise']) ? ' TTC' : '';
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Frais par chantier</h1>
            <p>Chaque chantier, dès que son devis est accepté, avec ses frais et ce qu'il vous reste. Visible par vous seul.</p>
        </div>
        <a class="btn" href="{{ route('expenses.create') }}"><x-icon name="plus" /> Nouveau frais</a>
    </div>

    <form method="GET" action="{{ route('expenses.index') }}" class="card" role="search">
        <label class="search-field" for="frais-q">
            <x-icon name="search" />
            <span class="visually-hidden">Rechercher un chantier</span>
            <input id="frais-q" type="search" name="q" value="{{ $q }}" placeholder="Client, n° de devis ou de facture, objet…" autocomplete="off">
        </label>
    </form>

    @if ($jobs->isEmpty())
        <div class="card empty-state">
            <p>{{ $q ? 'Aucun chantier pour « '.$q.' ».' : 'Aucun chantier pour le moment. Dès qu\'un devis est accepté, son chantier apparaît ici.' }}</p>
        </div>
    @else
        <div class="card">
            <ul class="stat-list">
                <li><span>Facturé{{ $ttc }}{{ $q ? '' : ' (tous chantiers)' }}</span><strong>{{ Money::format($totals['invoiced']) }}</strong></li>
                <li><span>Frais{{ $ttc }}</span><strong>{{ $totals['expenses'] ? '− ' : '' }}{{ Money::format($totals['expenses']) }}</strong></li>
                <li class="remaining"><span>Il vous reste{{ $ttc }}</span><strong class="{{ $totals['remaining'] < 0 ? 'text-danger' : '' }}">{{ Money::format($totals['remaining']) }}</strong></li>
            </ul>
        </div>

        <ul class="list" style="margin-top:1rem">
            @foreach ($jobs as $job)
                <li>
                    <a class="list-item" href="{{ $job['url'] }}">
                        <span class="list-main">
                            <strong>{{ $job['client']?->displayName() }} · {{ $job['title'] }}</strong>
                            <span class="muted small">{{ collect([
                                $job['quotes']->isNotEmpty() ? ($job['quotes']->count() > 1 ? $job['quotes']->count().' devis' : 'Devis '.$job['quotes']->first()->number) : null,
                                $job['numbers'], $job['address'],
                            ])->filter()->implode(' · ') }}</span>
                            <span class="small">{{ $job['expenses_count'] }} frais · {{ Money::format($job['expenses_ttc']) }}@if ($job['hours'] > 0) · {{ \App\Services\MeasurementCalculator::format($job['hours']) }} h · marge réelle {{ Money::format($job['planned'] - $job['expenses_total'] - $job['labor']) }}{{ $job['franchise'] ? '' : ' HT' }}@endif</span>
                        </span>
                        <span class="list-meta">
                            @if ($job['billed'])
                                <strong class="amount {{ $job['remaining_ttc'] < 0 ? 'text-danger' : '' }}">{{ Money::format($job['remaining_ttc']) }}</strong>
                            @else
                                <strong class="amount muted {{ $job['expected_ttc'] < 0 ? 'text-danger' : '' }}">{{ Money::format($job['expected_ttc']) }} <span class="small">prévu</span></strong>
                            @endif
                            @if ($job['fully'])
                                <span class="badge badge-success">Facturé entièrement</span>
                            @elseif ($job['billed'])
                                <span class="badge badge-warning">Facturé en partie · {{ $job['percent'] }} %</span>
                            @else
                                <span class="badge badge-info">En cours · pas encore facturé</span>
                            @endif
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

    @unless ($q)
        <a class="card list-item" href="{{ route('expenses.general') }}" style="margin-top:1rem">
            <span class="list-main"><strong>Frais généraux</strong><span class="muted small">Sans chantier : outillage, carburant, assurance du véhicule…</span></span>
            <span class="list-meta"><strong class="amount">{{ Money::format($general['expenses_ttc']) }}</strong><span class="small muted">{{ $general['expenses']->count() }} frais</span></span>
        </a>
    @endunless
@endsection
