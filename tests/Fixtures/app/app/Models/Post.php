<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

class Post extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        // the multi-tenant pattern: every query of a request sees its own user's posts
        static::addGlobalScope('mine', function (Builder $query) {
            if (Auth::check()) {
                $query->where('user_id', Auth::id());
            }
        });

        // and every post created belongs to the request's user
        static::creating(function (Post $post) {
            $post->user_id ??= Auth::id();
        });
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }
}
