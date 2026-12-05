<?php

namespace App\Support;

/**
 * Nuancier de la simulation de couleur : teintes courantes de toitures, façades,
 * zinguerie et menuiseries, avec leur référence RAL quand elle existe. Les couleurs
 * à l'écran sont approchées (d'où la mention « Simulation non contractuelle »).
 */
final class ColorPalette
{
    /** Zones que l'on peut recolorer, dans l'ordre affiché. */
    public const ZONES = [
        'toiture' => 'Toiture',
        'facade' => 'Façade',
        'menuiseries' => 'Menuiseries / volets',
        'zinguerie' => 'Zinguerie',
        'autre' => 'Autre',
    ];

    /** Groupe du nuancier proposé en premier pour chaque zone. */
    public const ZONE_GROUP = [
        'toiture' => 'toitures',
        'facade' => 'facades',
        'menuiseries' => 'menuiseries',
        'zinguerie' => 'menuiseries',
        'autre' => 'toitures',
    ];

    /** @return array<string, array{label: string, colors: list<array{name: string, ref: ?string, hex: string}>}> */
    public static function groups(): array
    {
        $c = fn (string $name, ?string $ref, string $hex) => ['name' => $name, 'ref' => $ref, 'hex' => $hex];

        return [
            'toitures' => ['label' => 'Toitures', 'colors' => [
                $c('Terre cuite naturelle', null, '#B4643C'),
                $c('Rouge tuile', 'RAL 8004', '#8E402A'),
                $c('Rouge oxyde', 'RAL 3009', '#642424'),
                $c('Rouge brun', 'RAL 3011', '#781F19'),
                $c('Tuile vieillie', null, '#8F5A42'),
                $c('Brun rouge', 'RAL 8012', '#59351F'),
                $c('Brun chocolat', 'RAL 8017', '#45322E'),
                $c('Brun gris', 'RAL 8019', '#403A3A'),
                $c('Ardoise naturelle', null, '#3B4044'),
                $c('Gris ardoise', 'RAL 7015', '#434B4D'),
                $c('Gris anthracite', 'RAL 7016', '#293133'),
                $c('Gris terre d\'ombre', 'RAL 7022', '#332F2C'),
                $c('Gris poussière', 'RAL 7037', '#7D7F7D'),
                $c('Noir foncé', 'RAL 9005', '#0A0A0A'),
            ]],
            'facades' => ['label' => 'Façades (enduits, peintures)', 'colors' => [
                $c('Blanc pur', 'RAL 9010', '#F1ECE1'),
                $c('Blanc crème', 'RAL 9001', '#E9E0D2'),
                $c('Blanc perlé', 'RAL 1013', '#E3D9C6'),
                $c('Ivoire clair', 'RAL 1015', '#E6D2B5'),
                $c('Ton pierre', null, '#D9CBB0'),
                $c('Sable clair', null, '#E3D3B1'),
                $c('Beige', 'RAL 1001', '#D0B084'),
                $c('Beige rosé', null, '#E2C9B6'),
                $c('Ocre jaune', null, '#D8B05E'),
                $c('Ocre rouge', null, '#B9653E'),
                $c('Gris clair', 'RAL 7035', '#CBD0CC'),
                $c('Gris silex', 'RAL 7032', '#B5B0A1'),
                $c('Gris taupe', null, '#8B8178'),
            ]],
            'menuiseries' => ['label' => 'Zinguerie, menuiseries, volets', 'colors' => [
                $c('Blanc signalisation', 'RAL 9016', '#F1F0EA'),
                $c('Ivoire clair', 'RAL 1015', '#E6D2B5'),
                $c('Zinc naturel', null, '#9CA3A8'),
                $c('Zinc pré-patiné anthracite', null, '#4A4E52'),
                $c('Cuivre', null, '#B87333'),
                $c('Aluminium blanc', 'RAL 9006', '#A1A1A0'),
                $c('Aluminium gris', 'RAL 9007', '#878581'),
                $c('Gris quartz', 'RAL 7039', '#6B665E'),
                $c('Gris anthracite', 'RAL 7016', '#293133'),
                $c('Brun chocolat', 'RAL 8017', '#45322E'),
                $c('Vert mousse', 'RAL 6005', '#0F4336'),
                $c('Bleu saphir', 'RAL 5003', '#1F3855'),
                $c('Rouge pourpre', 'RAL 3004', '#6B1C23'),
                $c('Noir foncé', 'RAL 9005', '#0A0A0A'),
            ]],
        ];
    }
}
