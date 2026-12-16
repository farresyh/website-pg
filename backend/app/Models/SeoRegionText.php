<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-154 PR 7b-3 addendum: a foreign region's SEO text. One row per region
 * (SG, PH); Malaysia's text is the primary's `AffiliateSeoSettings`. Blank
 * stays blank: the storefront then falls back to its own English default,
 * never to Malaysia's text.
 */
class SeoRegionText extends Model
{
    /** The four text fields every region has, in the order the admin shows them. */
    public const FIELDS = ['default_meta_title', 'default_meta_description', 'meta_title_template', 'meta_description_template'];

    protected $fillable = ['region', ...self::FIELDS];
}
