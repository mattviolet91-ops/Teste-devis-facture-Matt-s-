@extends('settings.layout', ['title' => 'Publication sur le site'])

@section('settings')
@if (session('error'))
    <div class="alert alert-error" role="alert">{{ session('error') }}</div>
@endif

<form method="POST" action="{{ route('settings.publishing') }}" class="card">
    @csrf
    @method('PUT')
    <h2>Votre site WordPress</h2>
    <p class="muted small">Pour publier vos chantiers dans la rubrique « {{ $category }} » de votre site. L'application ne touche à rien d'autre :
        elle ajoute des photos et des articles, toujours en brouillon d'abord, et ne supprime jamais rien.</p>

    <div class="wp-link">
        @if ($hasPassword && ($values['wp_username'] ?? '') !== '')
            <p class="small" style="margin:0 0 .5rem"><x-icon name="check-circle" /> Site relié avec l'identifiant « {{ $values['wp_username'] }} ».</p>
        @endif
        <a class="btn {{ $hasPassword ? 'btn-secondary' : '' }}" href="{{ route('settings.publishing.connect') }}"><x-icon name="link" /> {{ $hasPassword ? 'Relier de nouveau mon site WordPress' : 'Relier mon site WordPress' }}</a>
        <p class="small muted" style="margin:.5rem 0 0">Le plus simple : WordPress s'ouvre ({{ $siteUrl }}), vous vous connectez si besoin, puis vous touchez « Oui, j'approuve cette connexion ».
            L'identifiant et le mot de passe d'application reviennent ici tout seuls, sans rien copier. Vous pourrez retirer cet accès à tout moment dans votre profil WordPress.</p>
    </div>

    <div class="form-grid cols-2">
        <x-field name="wp_url" label="Adresse du site" type="url" :value="$values['wp_url'] ?? ''" :placeholder="$siteUrl" hint="Laisser vide : l'adresse de Réglages → Entreprise." inputmode="url" autocomplete="off" />
        <x-field name="wp_username" label="Identifiant WordPress" :value="$values['wp_username'] ?? ''" placeholder="Votre identifiant de connexion à WordPress" autocomplete="off" autocapitalize="none" />
        <div class="field span-2 @error('wp_app_password') has-error @enderror">
            <label for="wp_app_password">Mot de passe d'application</label>
            <input id="wp_app_password" type="password" name="wp_app_password" autocomplete="new-password" placeholder="{{ $hasPassword ? '•••• enregistré — laisser vide pour le garder' : 'xxxx xxxx xxxx xxxx xxxx xxxx' }}">
            <span class="hint">Pas votre mot de passe habituel : un mot de passe spécial, créé dans WordPress (voir ci-dessous). Il est enregistré chiffré.</span>
            @error('wp_app_password')<span class="error">{{ $message }}</span>@enderror
        </div>
        @if ($hasPassword)
            <label class="check span-2"><input type="checkbox" name="forget_password" value="1"> <span>Supprimer le mot de passe enregistré</span></label>
        @endif
        <x-field name="wp_category" label="Rubrique des chantiers" :value="$values['wp_category'] ?? ''" :placeholder="\App\Services\Publishing\PublishingSettings::DEFAULT_CATEGORY" hint="Créée sur le site au premier envoi si elle n'existe pas." />
        <x-field name="quote_url" label="Lien du bouton « Demander un devis »" type="url" :value="$values['quote_url'] ?? ''" :placeholder="$defaultQuoteUrl" hint="Laisser vide : votre formulaire de demande de devis." inputmode="url" />
        <x-field name="gallery_url" label="Lien « Voir toutes nos réalisations »" type="url" :value="$values['gallery_url'] ?? ''" :placeholder="$defaultGalleryUrl" hint="Laisser vide : votre page « Nos réalisations »." inputmode="url" />
    </div>

    <details>
        <summary class="small">Ou à la main : comment créer le mot de passe d'application ?</summary>
        <ol class="small" style="margin:.5rem 0 0;padding-left:1.25rem">
            <li>Connectez-vous à l'administration de votre site ({{ $siteUrl }}/wp-admin).</li>
            <li>Menu <strong>Comptes</strong> (ou Utilisateurs) → <strong>Profil</strong>.</li>
            <li>Tout en bas, partie <strong>Mots de passe d'application</strong> : nom « Application Matt's Couverture », puis <strong>Ajouter</strong>.</li>
            <li>Copiez le mot de passe affiché (24 lettres, en 6 groupes) et collez-le ici, avec votre identifiant WordPress.</li>
        </ol>
        <p class="small muted" style="margin:.5rem 0 0">Le compte doit être Administrateur ou Éditeur. Vous pouvez retirer cet accès à tout moment depuis la même page de WordPress.</p>
    </details>

    <h2 style="margin-top:1.5rem">Rédaction du texte par l'IA (Claude)</h2>
    <p class="muted small">À partir de vos photos, des travaux, de vos notes et de la ville, l'IA prépare un texte pour Google (environ 300 mots), que vous relisez avant tout envoi.
        Coût : environ 3 à 5 centimes par chantier, payés sur votre compte Claude. Les notes sont envoyées sans le nom du client ni son adresse ; Anthropic garde la demande 30 jours, puis l'efface.</p>
    <div class="form-grid cols-2">
        <div class="field span-2 @error('claude_key') has-error @enderror">
            <label for="claude_key">Clé de l'API Claude</label>
            <input id="claude_key" type="password" name="claude_key" autocomplete="off" placeholder="{{ $hasKey ? '•••• enregistrée — laisser vide pour la garder' : 'sk-ant-…' }}">
            <span class="hint">Enregistrée chiffrée. Sans clé, vous écrivez le texte vous-même.</span>
            @error('claude_key')<span class="error">{{ $message }}</span>@enderror
        </div>
        @if ($hasKey)
            <label class="check span-2"><input type="checkbox" name="forget_key" value="1"> <span>Supprimer la clé enregistrée</span></label>
        @endif
    </div>
    <details>
        <summary class="small">Comment obtenir une clé Claude ?</summary>
        <ol class="small" style="margin:.5rem 0 0;padding-left:1.25rem">
            <li>Ouvrez <strong>platform.claude.com</strong> et créez un compte (différent de l'abonnement Claude).</li>
            <li>Rubrique <strong>Billing</strong> : ajoutez un peu de crédit (5 $ suffisent pour plus de 100 chantiers).</li>
            <li>Rubrique <strong>API keys</strong> → <strong>Create key</strong>, nom « Matt's Couverture ».</li>
            <li>Copiez la clé (elle commence par « sk-ant- ») et collez-la ici. Ne la donnez à personne.</li>
        </ol>
    </details>

    <div class="form-actions"><button class="btn" type="submit">Enregistrer</button></div>
</form>

<div class="card">
    <h2>Vérifier</h2>
    <p class="muted small">Rien n'est publié ni rédigé pendant ces vérifications.</p>
    <div class="form-actions" style="justify-content:flex-start;flex-wrap:wrap">
        <form method="POST" action="{{ route('settings.publishing.wordpress') }}" data-busy="Connexion au site…">
            @csrf
            <button class="btn btn-secondary" type="submit" @disabled(! $hasPassword)><x-icon name="globe" /> Tester la connexion au site</button>
        </form>
        <form method="POST" action="{{ route('settings.publishing.claude') }}" data-busy="Vérification de la clé…">
            @csrf
            <button class="btn btn-secondary" type="submit" @disabled(! $hasKey)><x-icon name="sparkle" /> Tester la clé Claude</button>
        </form>
    </div>
    <p class="small muted" style="margin-bottom:0">Ensuite : <a href="{{ route('site-posts.create') }}">publier un chantier</a> · <a href="{{ route('site-posts.index') }}">chantiers publiés</a>.</p>
</div>
@endsection
