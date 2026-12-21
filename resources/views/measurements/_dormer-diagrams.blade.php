{{--
    Lucarnes : quoi mesurer, pour chaque sorte (fenêtre « Modèle de toiture »). De côté : le toit principal (trait
    en pente), la façade de la lucarne (H), sa profondeur au sol jusqu'où elle rejoint le toit (P). De face : la
    largeur (L) et la forme du toit de la lucarne. measure.js montre le dessin de la sorte choisie.
--}}
<div class="shape-diagrams dormer-diagrams" data-tpl-only="dormer" aria-hidden="true">
    @foreach (['gable', 'hip', 'shed', 'reverse'] as $type)
        @php
            // Bord haut du côté de la lucarne : horizontal (2 pans, croupe), montant (rampante) ou descendant (chien-assis).
            $back = ['gable' => [99, 52], 'hip' => [99, 52], 'shed' => [124, 35], 'reverse' => [83, 63]][$type];
        @endphp
        <svg data-dormer-diagram="{{ $type }}" viewBox="0 0 150 120" class="shape-diagram dormer-diagram" @unless ($type === 'gable') hidden @endunless>
            <line x1="6" y1="115" x2="148" y2="20" class="dim-line"/>
            @if ($type === 'gable' || $type === 'hip')
                <polygon points="34,53 99,53 123,36 34,36" class="roof"/>
            @elseif ($type === 'shed')
                <polygon points="33,54 124,35 124,32 33,51" class="roof"/>
            @else
                <polygon points="33,50 83,63 83,60 33,47" class="roof"/>
            @endif
            <polygon points="40,92 40,52 {{ $back[0] }},{{ $back[1] }}" class="shape"/>
            <line x1="28" y1="52" x2="28" y2="92" class="dim-line"/><text x="21" y="76" class="dim-text">H</text>
            <line x1="40" y1="93" x2="40" y2="104" class="dim-line dashed"/><line x1="{{ $back[0] }}" y1="{{ $back[1] + 1 }}" x2="{{ $back[0] }}" y2="104" class="dim-line dashed"/>
            <line x1="40" y1="104" x2="{{ $back[0] }}" y2="104" class="dim-line"/><text x="{{ (40 + $back[0]) / 2 }}" y="116" class="dim-text">P</text>
            @if ($type === 'shed' || $type === 'reverse')
                <text x="{{ $type === 'shed' ? 96 : 66 }}" y="{{ $type === 'shed' ? 30 : 48 }}" class="dim-text small-text">pente</text>
            @endif
            <text x="75" y="10" class="dim-text small-text">de côté</text>
        </svg>
        <svg data-dormer-diagram="{{ $type }}" viewBox="0 0 120 120" class="shape-diagram dormer-diagram" @unless ($type === 'gable') hidden @endunless>
            <line x1="8" y1="92" x2="112" y2="92" class="dim-line"/>
            @if ($type === 'gable')
                <polygon points="30,92 90,92 90,52 60,30 30,52" class="shape"/>
                <polyline points="25,55 60,28 95,55" class="dim-line"/>
                <text x="60" y="47" class="dim-text small-text">pente</text>
            @elseif ($type === 'hip')
                <rect x="30" y="52" width="60" height="40" class="shape"/>
                <polygon points="25,55 60,28 95,55" class="roof"/>
                <text x="60" y="49" class="dim-text small-text">croupe</text>
            @else
                <rect x="30" y="52" width="60" height="40" class="shape"/>
                <rect x="25" y="46" width="70" height="6" class="roof"/>
                <text x="60" y="40" class="dim-text small-text">{{ $type === 'shed' ? 'égout devant' : 'haut devant' }}</text>
            @endif
            <rect x="47" y="60" width="26" height="22" class="dim-line"/>
            <line x1="30" y1="104" x2="90" y2="104" class="dim-line"/><text x="60" y="116" class="dim-text">L</text>
            <line x1="100" y1="52" x2="100" y2="92" class="dim-line"/><text x="108" y="76" class="dim-text">H</text>
            <text x="60" y="10" class="dim-text small-text">de face</text>
        </svg>
    @endforeach
</div>
