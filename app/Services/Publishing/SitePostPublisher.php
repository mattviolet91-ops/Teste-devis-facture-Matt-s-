<?php

namespace App\Services\Publishing;

use App\Models\Photo;
use App\Models\SitePost;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Envoi d'un chantier sur le site : photos (texte alternatif « Travaux à Ville »), article
 * en brouillon dans la rubrique « Réalisations », puis mise en ligne ou retrait (retour en brouillon).
 */
class SitePostPublisher
{
    public function __construct(private readonly WordpressClient $wordpress, private readonly PublishingSettings $config) {}

    public function send(SitePost $post): void
    {
        $category = $this->wordpress->categoryId();

        $images = $post->imageList();
        $count = count($images);
        foreach ($images as $index => $image) {
            if (! empty($image['media_id'])) {
                continue;
            }
            $uploaded = $this->wordpress->uploadImage(
                Storage::disk('local')->path((string) $image['path']),
                $this->filename($post, $index),
                $this->alt($post, $image, $index, $count),
            );
            $images[$index]['media_id'] = $uploaded['id'];
            $images[$index]['media_url'] = $uploaded['url'];
            // Enregistré photo par photo : une coupure ne renvoie pas les photos déjà sur le site.
            $post->forceFill(['images' => $images])->save();
        }

        $saved = $this->wordpress->savePost($post->wp_post_id, [
            'title' => $post->title ?: $post->defaultTitle(),
            'content' => $this->content($post),
            'excerpt' => (string) $post->excerpt,
            'categories' => [$category],
            'featured_media' => (int) ($images[0]['media_id'] ?? 0),
        ]);

        $post->forceFill([
            'wp_post_id' => $saved['id'],
            'wp_link' => $saved['link'],
            'wp_status' => $saved['status'],
            'sent_at' => now(),
        ])->save();
    }

    public function publish(SitePost $post): void
    {
        $this->status($post, 'publish');
        $post->forceFill(['published_at' => $post->published_at ?? now()])->save();
    }

    /** Retire la page du site : l'article redevient un brouillon (rien n'est supprimé). */
    public function unpublish(SitePost $post): void
    {
        $this->status($post, 'draft');
    }

    private function status(SitePost $post, string $status): void
    {
        if (! $post->wp_post_id) {
            throw new WordpressException('Envoyez d\'abord le chantier sur le site.');
        }

        try {
            $saved = $this->wordpress->setStatus($post->wp_post_id, $status);
        } catch (WordpressException $e) {
            if ($e->status === 404 || $e->wpCode === 'rest_post_invalid_id') {
                $post->forceFill(['wp_post_id' => null, 'wp_link' => null, 'wp_status' => null])->save();

                throw new WordpressException('Cet article n\'existe plus sur le site (supprimé dans WordPress) : envoyez-le de nouveau.', 404);
            }
            throw $e;
        }

        $post->forceFill(['wp_status' => $saved['status'], 'wp_link' => $saved['link']])->save();
    }

    /** Contenu de l'article en blocs WordPress : photos, intertitres, paragraphes, lieu et bouton « Demander un devis ». */
    public function content(SitePost $post): string
    {
        $images = array_values(array_filter($post->imageList(), fn ($image) => ! empty($image['media_id'])));
        $count = count($post->imageList());
        $blocks = [];
        $next = 0;
        $addImage = function () use (&$next, &$blocks, $images, $post, $count) {
            if (isset($images[$next])) {
                $blocks[] = $this->image($images[$next], $this->alt($post, $images[$next], $next, $count));
                $next++;
            }
        };

        // Photo principale en tête (le site n'affiche pas l'image mise en avant dans l'article).
        $addImage();
        foreach ($post->filledSections() as $section) {
            if ($section['heading'] !== '') {
                $blocks[] = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">".e($section['heading'])."</h2>\n<!-- /wp:heading -->";
            }
            foreach (preg_split('/\R\s*\R/u', $section['text']) ?: [] as $paragraph) {
                if (trim($paragraph) !== '') {
                    $blocks[] = $this->paragraph(nl2br(e(trim($paragraph)), false));
                }
            }
            $addImage();
        }
        while ($next < count($images)) {
            $addImage();
        }

        $place = e($post->city).(SitePost::department($post->postal_code) ? ' ('.SitePost::department($post->postal_code).')' : '');
        $when = SitePost::monthLabel($post->work_month);
        $blocks[] = $this->paragraph('<strong>Lieu du chantier :</strong> '.$place.($when !== '' ? ' · <strong>Date :</strong> '.e($when) : ''));

        $blocks[] = "<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n"
            .'<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="'.e($this->config->quoteUrl()).'">Demander un devis</a></div>'
            ."\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->";

        return implode("\n\n", $blocks);
    }

    /** « Démoussage de toiture à Massy : après les travaux ». */
    public function alt(SitePost $post, array $image, int $index, int $count): string
    {
        $base = trim($post->work_type).' à '.trim($post->city);
        $moment = match ($image['category'] ?? null) {
            'avant' => 'avant les travaux',
            'pendant' => 'pendant les travaux',
            'apres' => 'après les travaux',
            default => null,
        };

        return mb_substr($base.' : '.($moment ?? ($count > 1 ? 'photo '.($index + 1).' sur '.$count : 'photo du chantier')), 0, 250);
    }

    private function filename(SitePost $post, int $index): string
    {
        $slug = Str::limit(Str::slug($post->work_type.' '.$post->city), 70, '');

        return ($slug !== '' ? $slug : 'chantier').'-'.($index + 1).'.jpg';
    }

    private function paragraph(string $html): string
    {
        return "<!-- wp:paragraph -->\n<p>".$html."</p>\n<!-- /wp:paragraph -->";
    }

    private function image(array $image, string $alt): string
    {
        $id = (int) $image['media_id'];

        return '<!-- wp:image {"id":'.$id.',"sizeSlug":"full","linkDestination":"none"} -->'."\n"
            .'<figure class="wp-block-image size-full"><img src="'.e((string) ($image['media_url'] ?? '')).'" alt="'.e($alt).'" class="wp-image-'.$id.'"/></figure>'
            ."\n<!-- /wp:image -->";
    }

    /** Fiche photo d'un chantier → photo de la page. @return array<string, mixed> */
    public static function fromPhoto(Photo $photo): array
    {
        return ['photo_id' => $photo->id, 'path' => $photo->path, 'thumb' => $photo->thumb_path, 'category' => $photo->category, 'media_id' => null, 'media_url' => null];
    }
}
