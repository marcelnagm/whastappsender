<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LandingPage extends Model
{
    protected $fillable = ['user_id', 'slug', 'name', 'headline', 'subheadline', 'body', 'image_url', 'accent_color', 'contact_form_id', 'active', 'views_count'];
    protected $casts = ['active' => 'boolean'];

    public function url(): string
    {
        return url('/lp/' . $this->slug);
    }
}
