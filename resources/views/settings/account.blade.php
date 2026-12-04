@extends('settings.layout', ['title' => 'Mon compte'])

@section('settings')
<div class="card" data-push data-push-key="{{ $pushKey }}" data-subscribe="{{ route('push.subscribe') }}"
    data-unsubscribe="{{ route('push.unsubscribe') }}" data-test="{{ route('push.test') }}">
    @csrf
    <h2>Notifications sur le téléphone</h2>
    <p class="muted small">Recevez une notification quand un client ouvre, accepte, refuse ou demande à modifier un devis, et avant l'échéance de votre assurance.
        Sur iPhone, ouvrez d'abord l'application depuis l'icône de l'écran d'accueil.</p>
    <p data-push-status role="status">Vérification…</p>
    <div class="action-bar">
        <button class="btn" type="button" data-push-enable hidden>Activer les notifications</button>
        <button class="btn btn-secondary" type="button" data-push-test hidden>Envoyer une notification de test</button>
        <button class="btn btn-secondary" type="button" data-push-disable hidden>Désactiver sur cet appareil</button>
    </div>
    @if ($devices->isNotEmpty())
        <p class="small muted" style="margin-bottom:0">Appareils abonnés : {{ $devices->count() }}</p>
    @endif
</div>
<script src="{{ asset('js/push.js') }}?v={{ filemtime(public_path('js/push.js')) }}" defer></script>

@php $feed = $user->calendar_token ? route('calendar.feed', $user->calendar_token) : null; @endphp
<div class="card" id="agenda" @if ($feed) data-share @endif>
    <h2>Agenda sur votre téléphone</h2>
    <p class="muted small">{{ $user->isAdmin() ? 'Les rendez-vous, chantiers, rappels et absences de toute l\'équipe' : 'Vos rendez-vous, chantiers, rappels et absences' }} apparaissent dans le calendrier de votre téléphone
        (Agenda de l'iPhone, Google Agenda) et se mettent à jour tout seuls, environ toutes les heures.</p>
    @if ($feed)
        <div class="field">
            <label for="calendar-link">Votre lien personnel</label>
            <input id="calendar-link" type="text" value="{{ $feed }}" readonly data-share-message>
        </div>
        <div class="share-buttons">
            <a class="btn" href="{{ preg_replace('#^https?://#', 'webcal://', $feed) }}"><x-icon name="calendar" /> Ajouter à mon agenda</a>
            <button class="btn btn-secondary" type="button" data-share-to="copy" data-copied="Lien copié ✓"><x-icon name="copy" /> Copier le lien</button>
        </div>
        <ul class="small">
            <li><strong>iPhone</strong> : touchez « Ajouter à mon agenda », puis « S'abonner ».</li>
            <li><strong>Android (Google Agenda)</strong> : sur un ordinateur, ouvrez Google Agenda → « Autres agendas » → « + » → « À partir de l'URL », puis collez le lien. L'agenda apparaît ensuite sur le téléphone.</li>
        </ul>
        <p class="small muted">Ce lien est secret : la personne qui l'a voit les rendez-vous (noms et adresses des clients). Ne le partagez pas ; en cas de doute, changez-le.</p>
        <div class="action-bar">
            <form method="POST" action="{{ route('settings.account.calendar') }}" data-confirm="Créer un nouveau lien ? L'ancien ne marchera plus : il faudra abonner de nouveau le calendrier du téléphone.">
                @csrf
                <button class="btn btn-secondary" type="submit"><x-icon name="refresh" /> Changer le lien</button>
            </form>
            <form method="POST" action="{{ route('settings.account.calendar.destroy') }}" data-confirm="Désactiver le lien ? Le calendrier du téléphone ne recevra plus votre agenda.">
                @csrf
                @method('DELETE')
                <button class="btn btn-secondary" type="submit">Désactiver</button>
            </form>
        </div>
    @else
        <form method="POST" action="{{ route('settings.account.calendar') }}">
            @csrf
            <button class="btn" type="submit"><x-icon name="calendar" /> Activer le lien</button>
        </form>
    @endif
</div>

<div class="card">
    <h2>Hors connexion</h2>
    <p class="muted small">Les pages ouvertes restent consultables sans réseau. Pour emporter toutes vos fiches clients, devis, factures et le planning,
        téléchargez-les ici (de préférence en Wi-Fi). Devis, clients, paiements et interventions saisis sans réseau sont envoyés automatiquement au retour du réseau.
        À la déconnexion, tout est effacé du téléphone.</p>
    <p class="small" data-offline-status role="status"></p>
    <button class="btn btn-secondary" type="button" data-offline-download>Télécharger pour le hors connexion</button>
</div>

<form method="POST" action="{{ route('settings.account.profile') }}" class="card">
    @csrf
    @method('PUT')
    <h2>Profil</h2>
    <div class="form-grid cols-2">
        <x-field name="name" label="Nom" :value="$user->name" required />
        <x-field name="email" label="Email de connexion" type="email" :value="$user->email" autocomplete="username" required />
    </div>
    <div class="form-actions"><button class="btn" type="submit">Enregistrer</button></div>
</form>

<form method="POST" action="{{ route('settings.account.password') }}" class="card">
    @csrf
    @method('PUT')
    <h2>Mot de passe</h2>
    <div class="form-grid cols-2">
        <x-field name="current_password" label="Mot de passe actuel" type="password" autocomplete="current-password" class="span-2" required />
        <x-field name="password" label="Nouveau mot de passe" type="password" autocomplete="new-password" hint="12 caractères minimum, avec des lettres et des chiffres." required />
        <x-field name="password_confirmation" label="Confirmation" type="password" autocomplete="new-password" required />
    </div>
    <div class="form-actions"><button class="btn" type="submit">Changer le mot de passe</button></div>
</form>

<div class="card">
    <h2>Dernière connexion</h2>
    <p class="muted" style="margin:0">
        @if ($user->last_login_at)
            {{ $user->last_login_at->locale('fr')->isoFormat('dddd D MMMM YYYY [à] HH:mm') }} — adresse IP {{ $user->last_login_ip }}
        @else
            —
        @endif
    </p>
</div>

<form method="POST" action="{{ route('settings.account.logout-others') }}" class="card">
    @csrf
    <h2>Sécurité</h2>
    <p class="muted small">Téléphone perdu, ordinateur partagé ? Déconnectez tous vos autres appareils. Vous restez connecté sur celui-ci.
        Une alerte vous est envoyée à chaque connexion depuis un nouvel appareil.</p>
    <div class="form-grid cols-2">
        <div class="field @error('current_password') has-error @enderror">
            <label for="logout-password">Votre mot de passe</label>
            <input id="logout-password" type="password" name="current_password" autocomplete="current-password" required>
            @error('current_password')<span class="error">{{ $message }}</span>@enderror
        </div>
    </div>
    <div class="form-actions">
        <button class="btn btn-secondary" type="submit">Déconnecter mes autres appareils</button>
        @if (auth()->user()->canOpen('settings.journal'))<a class="btn btn-secondary" href="{{ route('settings.journal', ['connexions' => 1]) }}">Voir les connexions</a>@endif
    </div>
</form>
@endsection
