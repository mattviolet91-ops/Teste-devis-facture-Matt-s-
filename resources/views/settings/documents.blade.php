@extends('settings.layout', ['title' => 'Documents PDF'])

@section('settings')
<form method="POST" action="{{ route('settings.documents') }}">
    @csrf
    @method('PUT')

    <p class="muted small">Ces informations sont imprimées sur les devis et les factures. Un document déjà envoyé garde le PDF de son envoi : les modifications ne s'appliquent qu'aux documents suivants.</p>

    @if (! $mediator)
        <div class="alert alert-warning">Aucun médiateur de la consommation n'est renseigné. C'est obligatoire pour travailler avec des particuliers : ajoutez-le dans <a href="{{ route('settings.company') }}">Réglages → Entreprise</a> dès votre adhésion.</div>
    @endif

    <div class="card" id="attestation">
        <h2>Attestation d'assurance décennale</h2>
        <p class="muted small">Le fichier de votre attestation (PDF ou photo) est ajouté en dernière page du PDF. L'encadré « Assurance décennale » reste toujours imprimé sur le document.</p>
        @if (! $certificate)
            <div class="alert alert-warning">Aucune attestation enregistrée : ajoutez le fichier dans <a href="{{ route('settings.insurance') }}">Réglages → Assurance</a>.</div>
        @endif
        <label class="check"><input type="checkbox" name="pdf[insurance_quotes]" value="1" @checked(old('pdf.insurance_quotes', $pdf['insurance_quotes'] ?? true))> <span>Sur les devis</span></label>
        <label class="check" style="margin-top:.5rem"><input type="checkbox" name="pdf[insurance_invoices]" value="1" @checked(old('pdf.insurance_invoices', $pdf['insurance_invoices'] ?? true))> <span>Sur les factures et avoirs</span></label>
    </div>

    <div class="card">
        <h2>Page de couverture</h2>
        <p class="muted small">Une première page à vos couleurs : logo, type de document, client, encadré d'assurance décennale et coordonnées. Les données d'assurance se modifient dans <a href="{{ route('settings.insurance') }}">Réglages → Assurance</a>.</p>
        <label class="check"><input type="checkbox" name="pdf[cover_quotes]" value="1" @checked(old('pdf.cover_quotes', $pdf['cover_quotes']))> <span>Sur les devis</span></label>
        <label class="check" style="margin-top:.5rem"><input type="checkbox" name="pdf[cover_invoices]" value="1" @checked(old('pdf.cover_invoices', $pdf['cover_invoices']))> <span>Sur les factures et avoirs</span></label>
        <div class="form-grid" style="margin-top:.75rem">
            <x-field name="pdf.presentation_text" label="Texte de présentation (facultatif)" type="textarea" rows="4" :value="$pdf['presentation_text']"
                placeholder="ex. Couvreur dans l'Essonne, nous intervenons pour l'entretien, la réparation et la rénovation de toitures…" hint="Imprimé sur la page de couverture." />
        </div>
    </div>

    <div class="card">
        <h2>Gestion des déchets (devis)</h2>
        <p class="muted small">Obligatoire sur les devis de travaux : modalités d'enlèvement, installation de collecte et coût. L'estimation des quantités se saisit sur chaque devis.</p>
        <div class="form-grid cols-2">
            <x-field name="pdf.waste_mention" label="Texte" type="textarea" rows="3" :value="$pdf['waste_mention']" class="span-2" required />
            <x-field name="pdf.waste_facility" label="Installation de collecte (nom, adresse, type)" :value="$pdf['waste_facility']" class="span-2"
                placeholder="ex. Déchetterie professionnelle …, adresse…" hint="À compléter : là où vous déposez les déchets de chantier." />
        </div>
    </div>

    <div class="card">
        <h2>Annexes des devis</h2>
        <label class="check"><input type="checkbox" name="pdf[cgv_enabled]" value="1" @checked(old('pdf.cgv_enabled', $pdf['cgv_enabled']))>
            <span>Joindre les conditions générales de vente</span></label>
        <div class="form-grid" style="margin-top:.75rem">
            <x-field name="pdf.cgv" label="Conditions générales de vente" type="textarea" rows="12" :value="$pdf['cgv']" hint="Un article par ligne. Le titre (« 3. Titre. ») est imprimé en gras." />
        </div>

    </div>

    <div class="card" id="rapports">
        <h2>Rapports et certificats</h2>
        <p class="muted small">Listes proposées dans les rapports de vérification et les certificats d'entretien (un élément par ligne). Le cachet de l'entreprise se dépose dans Réglages → Apparence.</p>
        <div class="form-grid cols-2">
            <x-field name="pdf.verification_points" label="Points contrôlés (rapport de vérification)" type="textarea" rows="10" :value="$pdf['verification_points'] ?? ''" />
            <x-field name="pdf.maintenance_operations" label="Opérations d'entretien (certificat)" type="textarea" rows="10" :value="$pdf['maintenance_operations'] ?? ''" />
        </div>
    </div>

    <div class="card" id="pages-publiques">
        <h2>Pages publiques (adresse client)</h2>
        <p class="muted small">Exigées par les réseaux de cartes pour le paiement en ligne. Visibles sur <a href="{{ route('portal.home') }}" target="_blank" rel="noopener">l'accueil de l'adresse client</a> :
            <a href="{{ route('portal.cgv') }}" target="_blank" rel="noopener">conditions générales</a>,
            <a href="{{ route('portal.refunds') }}" target="_blank" rel="noopener">remboursement et annulation</a>,
            <a href="{{ route('portal.legal') }}" target="_blank" rel="noopener">mentions légales</a>.</p>
        <div class="form-grid">
            <x-field name="pdf.refund_policy" label="Politique de remboursement et d'annulation" type="textarea" rows="12" :value="$pdf['refund_policy'] ?? ''" hint="Un article par ligne (« 3. Titre. Texte »). À relire : elle doit correspondre à vos conditions générales." />
            <x-field name="company.host" label="Hébergeur (mentions légales)" :value="$host" />
        </div>
    </div>

    <div class="form-actions">
        <button class="btn" type="submit">Enregistrer</button>
    </div>
</form>
@endsection
