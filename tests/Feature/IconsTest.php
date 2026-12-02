<?php

namespace Tests\Feature;

use App\Support\Guide;
use App\Support\Icon;
use App\Support\Navigation;
use Illuminate\Support\Facades\File;
use Illuminate\View\ComponentAttributeBag;
use ReflectionClass;
use Tests\TestCase;

/** Toutes les icônes demandées par les pages existent (une icône manquante s'afficherait vide). */
class IconsTest extends TestCase
{
    public function test_every_icon_used_in_the_application_exists(): void
    {
        $used = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            $content = $file->getContents();
            preg_match_all('/x-icon name="([a-z-]+)"/', $content, $static);
            foreach ($static[1] as $name) {
                $used[$name][] = $file->getRelativePathname();
            }
            // Icônes choisies dans le code de la page : x-icon :name="… 'eye' : 'send' …"
            preg_match_all('/x-icon :name="([^"]+)"/', $content, $dynamic);
            foreach ($dynamic[1] as $expression) {
                preg_match_all("/=> '([a-z-]+)'|\\? '([a-z-]+)' : '([a-z-]+)'/", $expression, $names);
                foreach (array_filter(array_merge($names[1], $names[2], $names[3])) as $name) {
                    $used[$name][] = $file->getRelativePathname();
                }
            }
            // Listes d'icônes : ['Libellé', 'icone', …] et match (…) { 'x' => 'icone' }
            preg_match_all("/\\['[^']+', '([a-z-]+)', (?:route|null)/", $content, $lists);
            foreach ($lists[1] as $name) {
                $used[$name][] = $file->getRelativePathname();
            }
        }
        foreach (Navigation::ITEMS as $item) {
            $used[$item[1]][] = 'Navigation';
        }
        $all = (new ReflectionClass(Guide::class))->getMethod('all');
        foreach ($all->invoke(null) as $section) {
            $used[$section['icon']][] = 'Guide';
        }

        $missing = array_filter(array_keys($used), fn ($name) => ! Icon::exists($name));
        $this->assertSame([], array_values($missing), 'Icônes manquantes : '.implode(', ', array_map(fn ($n) => $n.' ('.implode(', ', array_unique($used[$n])).')', $missing)));
        $this->assertGreaterThan(40, count($used));
    }

    public function test_icons_are_two_tone_svg_without_external_resources(): void
    {
        $html = view('components.icon', ['name' => 'house', 'attributes' => new ComponentAttributeBag])->render();
        $this->assertStringContainsString('viewBox="0 0 256 256"', $html);
        $this->assertStringContainsString('class="duo"', $html);
        $this->assertStringNotContainsString('http', str_replace('http://www.w3.org', '', $html));
        $this->assertFileExists(resource_path('icons/LICENSE-phosphor.txt'));
    }
}
