@extends('layouts.app', ['title' => 'Chantiers sur le site'])

@section('content')
    <div class="page-head">
        <div>
            <h1>Chantiers sur le site</h1>
            <p>Vos réalisations publiées sur votre site internet, pour être trouvé sur Google ville par ville.</p>
        </div>
        <a class="btn" href="{{ route('site-posts.create') }}"><x-icon name="plus" /> Publier un chantier</a>
    </div>

    @if (session('error'))
        <div class="alert alert-error" role="alert">{{ session('error') }}</div>
    @endif
    @unless ($ready)
        <div class="alert alert-warning">Votre site n'est pas encore relié :
            @if (auth()->user()->canOpen('settings.publishing'))<a href="{{ route('settings.publishing') }}">Réglages → Publication sur le site</a>@else Réglages → Publication sur le site @endif.</div>
    @endunless

    @if ($posts->isEmpty())
        <div class="card empty"><x-icon name="globe" /><h2>Aucun chantier publié</h2>
            <p class="muted">Choisissez des photos, dites ce que vous avez fait : la page est prête en une minute.</p>
            <a class="btn" href="{{ route('site-posts.create') }}">Publier un chantier</a></div>
    @else
        <div class="card">
            <ul class="stat-list">
                @foreach ($posts as $post)
                    <li>
                        <a href="{{ route('site-posts.edit', $post) }}"><strong>{{ $post->title ?: $post->defaultTitle() }}</strong></a>
                        <span class="small" style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;justify-content:flex-end">
                            <span class="badge {{ $post->statusBadge() }}">{{ $post->statusLabel() }}</span>
                            @if ($post->isOnline() && $post->wp_link)<a href="{{ $post->wp_link }}" target="_blank" rel="noopener">Voir la page</a>@endif
                        </span>
                    </li>
                @endforeach
            </ul>
            {{ $posts->links() }}
        </div>
    @endif
@endsection
