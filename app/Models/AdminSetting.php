<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminSetting extends Model
{
    protected $fillable = [
        'name',
        'email',
        'phone',
        'designation',
        'address',
        'bio',
        'profile_image'
    ];
}