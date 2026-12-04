<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Unit extends Model
{
    public $timestamps = false;

    protected $table = 'units';

    protected $fillable = [
        'code',
        'name',
    ];

    public function baseProducts(): HasMany
    {
        return $this->hasMany(Product::class, 'base_unit_id');
    }

    public function productUoms(): HasMany
    {
        return $this->hasMany(ProductUom::class, 'unit_id');
    }
}
