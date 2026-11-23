<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-146 decision 15: a SKU the optimizer never touches. */
class DigiflazzSellerPin extends Model
{
    protected $fillable = ['sku', 'note'];
}
