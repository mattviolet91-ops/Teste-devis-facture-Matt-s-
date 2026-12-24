@extends('layouts.app')

@php
    $tabs = [
        'settings.company' => 'Entreprise',
        'settings.branding' => 'Apparence',
        'settings.display' => 'Mon affichage',
        'settings.vat' => 'TVA & unités',
        'settings.numbering' => 'Numérotation',
        'settings.documents' => 'Documents PDF',
        'settings.insurance' => 'Assurance',
        'settings.emails' => 'Emails',
        'settings.payments' => 'Paiement en ligne',
        'settings.site-form' => 'Formulaire du site',
        'settings.publishing' => 'Publication sur le site',
        'settings.texts' => 'Textes types',
        'settings.materials' => 'Matériaux',
        'settings.labor' => 'Main d\'œuvre',
        'settings.account' => 'Mon compte',
        'settings.users' => 'Comptes',
        'settings.api' => 'Accès Claude',
        'settings.backups' => 'Sauvegardes',
        'settings.journal' => 'Journal',
    ];
    // Compte commercial : seulement ce qu'il peut ouvrir (Mon compte).
    $tabs = array_filter($tabs, fn ($route) => auth()->user()->canOpen($route), ARRAY_FILTER_USE_KEY);
@endphp

@section('content')
    <div class="page-head"><h1>Réglages</h1></div>
    <nav class="tabs" aria-label="Rubriques des réglages">
        @foreach ($tabs as $route => $label)
            <a href="{{ route($route) }}" class="{{ request()->routeIs($route) ? 'is-active' : '' }}" @if (request()->routeIs($route)) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    @yield('settings')
@endsection
