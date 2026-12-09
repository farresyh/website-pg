<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-083 2026-12-09 addendum, decision 8: one account's code and name, where the panel changed them. Written only by `ChartOfAccounts::save()`. */
class AccountCodeOverride extends Model
{
    protected $fillable = ['account_key', 'code', 'name', 'updated_by'];
}
