<?php

namespace App\Services\Publishing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Le site WordPress, par son API (wp-json) et un mot de passe d'application :
 * compte, rubrique « Réalisations », photos et articles. Rien n'est jamais supprimé du site.
 */
class WordpressClient
{
    public function __construct(private readonly PublishingSettings $config) {}

    /** @return array{name: string, can_publish: bool, can_upload: bool} */
    public function account(): array
    {
        $data = $this->call('get', 'users/me', ['context' => 'edit']);
        $capabilities = (array) ($data['capabilities'] ?? []);

        return [
            'name' => $this->clean((string) ($data['name'] ?? $this->config->username())),
            'can_publish' => ! empty($capabilities['publish_posts']),
            'can_upload' => ! empty($capabilities['upload_files']),
        ];
    }

    /** Rubrique des chantiers (« Réalisations ») : retrouvée par son nom, créée si elle n'existe pas. */
    public function categoryId(): int
    {
        $known = $this->config->categoryId();
        if ($known) {
            try {
                $this->call('get', 'categories/'.$known, ['_fields' => 'id']);

                return $known;
            } catch (WordpressException $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
            }
        }

        $name = $this->config->category();
        foreach ((array) $this->call('get', 'categories', ['search' => $name, 'per_page' => 100, '_fields' => 'id,name']) as $category) {
            if (mb_strtolower($this->clean((string) ($category['name'] ?? ''))) === mb_strtolower($name)) {
                return $this->remember((int) $category['id']);
            }
        }

        try {
            $created = $this->call('post', 'categories', ['name' => $name]);
        } catch (WordpressException $e) {
            // Rubrique déjà là sous un autre nom (accent, majuscule) : WordPress donne son numéro.
            $existing = (int) ($e->details['term_id'] ?? 0);
            if ($e->wpCode === 'term_exists' && $existing > 0) {
                return $this->remember($existing);
            }
            throw $e;
        }

        return $this->remember((int) $created['id']);
    }

    /** @return array{id: int, url: string} */
    public function uploadImage(string $file, string $filename, string $alt): array
    {
        $contents = @file_get_contents($file);
        if ($contents === false) {
            throw new WordpressException('Photo introuvable dans l\'application : retirez-la puis ajoutez-la de nouveau.');
        }

        $data = $this->send(fn (PendingRequest $http) => $http
            ->withHeaders(['Content-Disposition' => 'attachment; filename="'.$filename.'"'])
            ->withBody($contents, 'image/jpeg')
            ->post('media'));
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            throw new WordpressException('Le site n\'a pas accepté la photo.');
        }
        $this->call('post', 'media/'.$id, ['alt_text' => $alt, 'title' => $alt]);

        return ['id' => $id, 'url' => (string) ($data['source_url'] ?? '')];
    }

    /**
     * Crée l'article, ou le met à jour s'il existe encore sur le site.
     *
     * @param  array<string, mixed>  $fields
     * @return array{id: int, link: string, status: string}
     */
    public function savePost(?int $id, array $fields): array
    {
        if ($id) {
            try {
                return $this->post($this->call('post', 'posts/'.$id, $fields));
            } catch (WordpressException $e) {
                // Article supprimé définitivement dans WordPress : on en crée un nouveau, en brouillon.
                if ($e->status !== 404 && $e->wpCode !== 'rest_post_invalid_id') {
                    throw $e;
                }
            }
        }

        return $this->post($this->call('post', 'posts', $fields + ['status' => 'draft']));
    }

    /** @return array{id: int, link: string, status: string} */
    public function setStatus(int $id, string $status): array
    {
        return $this->post($this->call('post', 'posts/'.$id, ['status' => $status]));
    }

    /** @return array{id: int, link: string, status: string} */
    private function post(array $data): array
    {
        return ['id' => (int) ($data['id'] ?? 0), 'link' => (string) ($data['link'] ?? ''), 'status' => (string) ($data['status'] ?? 'draft')];
    }

    private function remember(int $id): int
    {
        $this->config->rememberCategory($id);

        return $id;
    }

    /** @param  array<string, mixed>  $data */
    private function call(string $method, string $path, array $data = []): array
    {
        return $this->send(fn (PendingRequest $http) => $method === 'get' ? $http->get($path, $data) : $http->asJson()->post($path, $data));
    }

    /** @param  callable(PendingRequest): Response  $request */
    private function send(callable $request): array
    {
        if (! $this->config->wordpressReady()) {
            throw new WordpressException('Reliez d\'abord votre site : Réglages → Publication sur le site (adresse en https, identifiant et mot de passe d\'application).');
        }

        $http = Http::baseUrl($this->config->siteUrl().'/wp-json/wp/v2/')
            ->withBasicAuth($this->config->username(), (string) $this->config->appPassword())
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(60);

        try {
            $response = $request($http);
        } catch (ConnectionException) {
            throw new WordpressException('Le site '.$this->config->siteUrl().' ne répond pas : vérifiez l\'adresse dans Réglages → Publication sur le site, puis réessayez.');
        } catch (RequestException $e) {
            // Réponse coupée, ou renvoyée par un intermédiaire (pare-feu, relais) : lue comme une réponse du site.
            $response = $e->response;
        } catch (Throwable $e) {
            report($e);

            throw new WordpressException('Le site a répondu de façon inhabituelle : réessayez dans quelques minutes. Si cela continue, vérifiez l\'adresse du site dans Réglages → Publication sur le site.');
        }

        return $this->check($response);
    }

    private function check(Response $response): array
    {
        $json = $response->json();
        if ($response->successful()) {
            if (! is_array($json)) {
                throw new WordpressException('Le site a répondu, mais pas comme WordPress : une extension de sécurité bloque peut-être l\'accès par l\'application.', $response->status());
            }

            return $json;
        }

        $code = is_array($json) ? (string) ($json['code'] ?? '') : '';
        $message = is_array($json) ? $this->clean((string) ($json['message'] ?? '')) : '';
        $said = $message !== '' ? ' (message du site : « '.mb_strimwidth($message, 0, 160, '…').' »)' : '';
        $status = $response->status();

        $text = match (true) {
            $code === 'rest_not_logged_in' => 'Le mot de passe d\'application n\'arrive pas jusqu\'à WordPress : l\'hébergement filtre peut-être la connexion. Vérifiez l\'identifiant et le mot de passe, puis réessayez'.$said.'.',
            $status === 401 => 'WordPress refuse la connexion : vérifiez l\'identifiant et le mot de passe d\'application dans Réglages → Publication sur le site'.$said.'.',
            $status === 403 && ! is_array($json) => 'Le site a bloqué la demande de l\'application (filtre de sécurité) : réessayez plus tard ; si cela continue, une extension de sécurité bloque peut-être l\'accès.',
            $status === 403 => 'Ce compte WordPress n\'a pas le droit de faire cela : il faut un compte Administrateur ou Éditeur'.$said.'.',
            $code === 'rest_no_route' || ($status === 404 && $code === '') => 'Cette adresse ne répond pas comme un site WordPress : vérifiez l\'adresse du site dans Réglages → Publication sur le site.',
            $status === 413 => 'Photo trop lourde pour le site.',
            $status === 429 => 'Le site reçoit trop de demandes pour le moment : réessayez dans quelques minutes.',
            $status >= 500 => 'Le site est momentanément indisponible (erreur '.$status.') : réessayez dans quelques minutes.',
            default => 'WordPress a répondu une erreur ('.$status.')'.$said.'.',
        };

        $exception = new WordpressException($text, $status, $code);
        $exception->details = is_array($json['data'] ?? null) ? $json['data'] : [];

        throw $exception;
    }

    private function clean(string $text): string
    {
        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
