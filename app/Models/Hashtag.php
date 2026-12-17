<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Hashtag extends Model
{
    protected $fillable = ['tag', 'usages_count'];

    public function posts()
    {
        return $this->belongsToMany(Post::class, 'post_hashtag');
    }

    public function postcards()
    {
        return $this->belongsToMany(Postcard::class, 'hashtag_postcard');
    }

    public function trends()
    {
        return $this->belongsToMany(Trend::class, 'hashtag_trend');
    }

    public function followers()
    {
        return $this->belongsToMany(User::class, 'hashtag_follows')->withTimestamps();
    }

    /**
     * Normalize a single hashtag string (lowercase, alphanumeric + underscore, 2..50 chars).
     */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $cleaned = mb_strtolower(preg_replace('/[^\p{L}\p{N}_]+/u', '', ltrim(trim($raw), '#')) ?? '');
        $len = mb_strlen($cleaned);

        return ($len >= 2 && $len <= 50) ? $cleaned : null;
    }

    /**
     * Recalculate total public active usages across postcards and trends.
     */
    public function refreshUsagesCount(): void
    {
        $postcardsCount = $this->postcards()->active()->where('privacy', 'public')->count();
        $trendsCount = $this->trends()->count();

        $this->update([
            'usages_count' => $postcardsCount + $trendsCount,
        ]);
    }

    /**
     * Extract #tags from text, normalized to lowercase without the hash.
     *
     * @return string[]
     */
    public static function extract(string $text): array
    {
        preg_match_all('/#([\p{L}\p{N}_]{2,50})/u', $text, $matches);

        return array_values(array_unique(array_map(
            fn ($tag) => mb_strtolower($tag),
            $matches[1] ?? []
        )));
    }

    /**
     * Extract normalized tags from a Trend's caption and interest_tags array.
     *
     * @return string[]
     */
    public static function extractFromTrend(Trend $trend): array
    {
        $fromCaption = static::extract((string) ($trend->caption ?? ''));

        $fromInterests = [];
        foreach ((array) ($trend->interest_tags ?? []) as $raw) {
            if (! is_string($raw)) {
                continue;
            }
            $cleaned = mb_strtolower(preg_replace('/[^\p{L}\p{N}_]+/u', '', ltrim(trim($raw), '#')) ?? '');
            if (mb_strlen($cleaned) >= 2 && mb_strlen($cleaned) <= 50) {
                $fromInterests[] = $cleaned;
            }
        }

        return array_values(array_unique(array_merge($fromCaption, $fromInterests)));
    }
}
