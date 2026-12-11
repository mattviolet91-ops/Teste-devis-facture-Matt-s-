{{-- Pente mesurée avec le téléphone posé à plat (capteur d'inclinaison), reportée dans la case de la pente. --}}
<dialog class="sheet" id="slope-meter" aria-labelledby="slope-meter-title" data-slope-meter>
    <div class="card-head">
        <h2 id="slope-meter-title">Mesurer la pente</h2>
        <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
    </div>
    <p class="small muted" style="margin-top:0">Posez le téléphone bien à plat sur la couverture, un chevron ou un liteau, dans le sens de la pente (écran vers le haut ou vers le bas). Attendez que la valeur se stabilise.</p>
    <div class="slope-meter">
        <svg viewBox="0 0 200 112" class="slope-gauge" aria-hidden="true">
            <line x1="20" y1="100" x2="190" y2="100" class="slope-ground"/>
            <path d="M80 100 A60 60 0 0 0 20 40" class="slope-arc"/>
            <g data-slope-needle transform="rotate(0 20 100)"><line x1="20" y1="100" x2="190" y2="100" class="slope-roof"/></g>
            <circle cx="20" cy="100" r="5" class="slope-pivot"/>
        </svg>
        <p class="slope-value"><strong data-slope-deg>—</strong> <span data-slope-pct></span></p>
    </div>
    <p class="small slope-status" data-slope-status aria-live="polite">Mesure en cours…</p>
    <div class="form-actions">
        <button type="button" class="btn btn-secondary" data-slope-hold>Figer</button>
        <button type="button" class="btn" data-slope-use disabled><x-icon name="check" /> Utiliser cette pente</button>
    </div>
</dialog>
