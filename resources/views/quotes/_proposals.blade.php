{{-- Plusieurs propositions pour le même travail (méthodes différentes). Attend : $quote ; $group (facultatif). --}}
@php
    use App\Services\ProposalService;
    use App\Support\Money;
    $group ??= $quote->proposals();
    $letters = ProposalService::letters($group);
    $canAdd = ProposalService::canAdd($quote, $group);
@endphp
@if ($group->count() > 1)
    <div class="card" id="propositions">
        <div class="card-head">
            <h2><x-icon name="files" class="card-title-icon" /> Propositions pour ce travail</h2>
            <span class="muted small">{{ $group->count() }} méthodes</span>
        </div>
        @php $chosen = $group->firstWhere('status', 'accepted'); @endphp
        <p class="small muted" style="margin-top:0">
            @if ($chosen)
                Le client a choisi la proposition {{ $letters[$chosen->id] }}{{ $chosen->proposal_label ? ' ('.$chosen->proposal_label.')' : '' }} ; les autres sont « Non retenu ».
            @else
                Le client reçoit toutes les propositions ensemble et en accepte une ; les autres passent alors en « Non retenu ».
            @endif
        </p>
        <ul class="list proposal-list">
            @foreach ($group as $p)
                <li>
                    <a class="list-item {{ $p->id === $quote->id ? 'is-current' : '' }}" href="{{ route('quotes.show', $p) }}" @if ($p->id === $quote->id) aria-current="page" @endif>
                        <span class="proposal-letter" aria-hidden="true">{{ $letters[$p->id] }}</span>
                        <span class="list-main">
                            <strong>{{ $p->proposal_label ?: 'Proposition '.$letters[$p->id] }}</strong>
                            <span class="muted small">{{ $p->displayNumber() }}@if ($p->isDraft() && $p->replaces_id) · modification en cours @endif</span>
                        </span>
                        <span class="list-meta">
                            <strong class="amount">{{ Money::format($p->total_ttc) }}</strong>
                            @include('quotes._status', ['quote' => $p])
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
        @error('proposal')<div class="alert alert-error" role="alert" style="margin-top:.75rem">{{ $message }}</div>@enderror
        {{-- Le client change d'avis après avoir accepté une proposition. --}}
        @if ($chosen && $chosen->id !== $quote->id && $quote->status === 'not_chosen')
            <div class="proposal-switch">
                <p><strong>Le client préfère finalement cette proposition ?</strong> Reproposez-la : il pourra la signer, ou vous noterez son accord. La proposition {{ $letters[$chosen->id] }} reste acceptée jusque-là ; ensuite, elle passe en « Non retenu » et son chantier suit.</p>
                @if ($problem = app(ProposalService::class)->reopenProblem($quote))
                    <p class="small muted" style="margin-bottom:0">{{ $problem }}</p>
                @else
                    <form method="POST" action="{{ route('quotes.proposal.reopen', $quote) }}" data-confirm="Reproposer cette proposition au client ? La proposition {{ $letters[$chosen->id] }} reste acceptée tant qu'il n'a pas accepté celle-ci.">
                        @csrf
                        <button class="btn" type="submit"><x-icon name="refresh" /> Le client préfère cette proposition</button>
                    </form>
                @endif
            </div>
        @elseif ($chosen && $chosen->id !== $quote->id && in_array($quote->status, ProposalService::OPEN, true))
            <div class="proposal-switch">
                <p><strong>Proposition reproposée au client.</strong> Il avait accepté la proposition {{ $letters[$chosen->id] }} : s'il accepte celle-ci (signature en ligne ou sur place, ou « Accepté »), elle la remplacera.</p>
                <form method="POST" action="{{ route('quotes.proposal.keep', $quote) }}">
                    @csrf
                    <button class="btn btn-secondary" type="submit">Le client garde la proposition {{ $letters[$chosen->id] }}</button>
                </form>
            </div>
        @endif
        @if ($quote->isDraft() && $quote->proposal_group)
            <form method="POST" action="{{ route('quotes.proposal.update', $quote) }}" class="proposal-rename">
                @csrf
                @method('PUT')
                <div class="field">
                    <label for="proposal-label">Méthode de la proposition {{ $letters[$quote->id] ?? '' }}</label>
                    <input id="proposal-label" type="text" name="proposal_label" value="{{ old('proposal_label', $quote->proposal_label) }}" maxlength="120" required placeholder="ex. Couverture en bac acier">
                </div>
                <button class="btn btn-secondary btn-sm" type="submit">Renommer</button>
            </form>
        @endif
        @if ($canAdd)
            <div class="form-actions"><button class="btn btn-secondary" type="button" data-open-sheet="proposal-dialog"><x-icon name="plus" /> Autre proposition</button></div>
        @endif
    </div>
@endif

@if ($canAdd)
    <dialog class="sheet" id="proposal-dialog" aria-labelledby="proposal-title">
        <form method="POST" action="{{ route('quotes.proposal.add', $quote) }}">
            @csrf
            <div class="card-head">
                <h2 id="proposal-title">Autre proposition pour ce travail</h2>
                <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
            </div>
            <p class="small muted" style="margin-top:0">Même client, même chantier, autre façon de faire (ex. tuiles ou bac acier, réparation ou réfection). Une copie de ce devis est créée : adaptez ses lignes. Les propositions partent ensemble, avec le même numéro et une lettre (-A, -B…), et le client en accepte une.</p>
            @if ($quote->isDraft() || ! $quote->proposal_label)
                <div class="field">
                    <label for="current-label">Méthode de ce devis{{ $quote->proposal_group ? '' : ' (proposition A)' }}</label>
                    <input id="current-label" type="text" name="current_label" value="{{ old('current_label', $quote->proposal_label) }}" maxlength="120" @if (! $quote->proposal_label) required @endif placeholder="ex. Réfection complète en tuiles">
                </div>
            @endif
            <div class="field">
                <label for="new-label">Méthode de la nouvelle proposition</label>
                <input id="new-label" type="text" name="new_label" value="{{ old('new_label') }}" maxlength="120" required placeholder="ex. Couverture en bac acier">
            </div>
            @if (! $quote->isDraft())
                <p class="small muted">Ce devis est déjà envoyé : la nouvelle proposition sera envoyée à part, avec le même numéro et la lettre suivante.</p>
            @endif
            <div class="form-actions"><button class="btn" type="submit"><x-icon name="copy" /> Créer la proposition</button></div>
        </form>
    </dialog>
@endif
