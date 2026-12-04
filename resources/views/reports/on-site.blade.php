@extends('layouts.portal', ['title' => 'Réception des travaux'])

{{-- Écran tendu au client pendant la visite de fin de chantier : pas de menu de gestion. --}}
@section('content')
    <p><a class="small" href="{{ route('reports.show', $report) }}">← Retour (réservé à l'entreprise)</a></p>
    <div class="page-head">
        <div>
            <h1>Réception des travaux</h1>
            <p>{{ $report->title }}</p>
        </div>
    </div>
    @include('reports._reception', ['action' => route('reports.on-site.sign', $report), 'pdfUrl' => route('reports.pdf', $report)])
@endsection
