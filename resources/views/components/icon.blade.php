@props(['name'])
{{-- Icônes Phosphor (licence MIT, resources/icons). Le trait suit la couleur du texte ; le fond (.duo) est teinté selon le contexte. --}}
<svg {{ $attributes->merge(['class' => 'icon']) }} viewBox="0 0 256 256" fill="currentColor" aria-hidden="true" focusable="false">{!! \App\Support\Icon::inner($name) !!}</svg>
