<?php

namespace App\Models;

use App\Support\CategoryCodes;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string|null $code
 * @property bool $menu_only
 */
class Category extends Model
{
    public const LABELS = ['starter' => 'Entrée', 'main' => 'Plat', 'chef_main' => 'Plat du chef', 'side' => 'Accompagnement', 'dessert' => 'Dessert', 'drink' => 'Boisson'];

    protected $guarded = [];

    protected $attributes = ['menu_only' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['menu_only' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => app(CategoryCodes::class)->forget());
        static::deleted(fn () => app(CategoryCodes::class)->forget());
    }
}
