<?php

// Allergen table shown on /allergenes (regulatory information, EU regulation 1169/2011).
// Source: "Tableau des allergènes – plats et desserts" supplied by the restaurant.
// true = the allergen is in the recipe. Update this file whenever a recipe or a supplier changes.

return [
    'updated_at' => '2026-11-20',

    'tables' => [
        [
            'title' => 'Plats',
            'allergens' => ['Gluten', 'Crustacés', 'Œufs', 'Poisson', 'Arachides', 'Soja', 'Lait', 'Sésame'],
            'dishes' => [
                'Poké bowl saumon' => [false, false, false, true, false, true, false, true],
                'Poké bowl poulet' => [false, false, false, false, false, true, false, true],
                'Bo Bun bœuf' => [true, false, false, false, true, true, false, true],
                'Bo Bun veggie' => [true, false, false, false, true, true, false, true],
                'Box du chef' => [true, true, true, false, false, true, false, false],
                'Sushi cake saumon' => [false, false, false, true, false, true, false, true],
                'Sushi cake poulet' => [false, false, false, false, false, true, false, true],
                'Pik Kaï' => [true, false, false, false, false, false, false, false],
                'Pad Thaï' => [false, true, true, false, true, true, false, false],
                'Loc Lac' => [true, false, false, false, false, true, false, false],
                'Nouilles sautées et poulet frit' => [true, false, true, false, false, true, false, false],
                'Bibimbap' => [false, false, true, false, false, true, false, true],
                'Bœuf au saté' => [false, false, false, false, true, true, false, false],
                'Udon sautés et poulet frit' => [true, false, true, false, false, true, false, false],
                'Crousty poulet' => [true, false, true, false, false, false, false, false],
            ],
        ],
        [
            'title' => 'Desserts',
            'allergens' => ['Gluten', 'Œufs', 'Lait', 'Fruits à coque'],
            'dishes' => [
                'Tiramisu framboise' => [true, true, false, false],
                'Mango rice' => [false, false, true, false],
                'Fondant chocolat' => [true, true, true, false],
                'Croffle' => [true, true, true, true],
            ],
        ],
    ],
];
