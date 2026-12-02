@props(['client' => null, 'size' => null])
{{-- Pastille aux initiales du client ; sa couleur (8 teintes) reste la même d'une page à l'autre. --}}
@php $hue = $client ? ((int) $client->id) % 8 : null; @endphp
<span {{ $attributes->merge(['class' => 'avatar'.($size === 'lg' ? ' avatar-lg' : '').($hue === null ? ' avatar-muted' : ' hue-'.$hue)]) }} aria-hidden="true">{{ $client?->initials() ?? '?' }}</span>
