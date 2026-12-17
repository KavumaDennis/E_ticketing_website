<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Backfill legacy posts and experiences into the canonical postcards
     * tables, retaining the original row ids in `legacy_post_id` /
     * `legacy_experience_id` so relationships can be audited or restored.
     *
     * The legacy tables are intentionally left untouched; a later migration
     * may retire them once every consumer has moved and the backfill has been
     * verified in production.
     */
    public function up(): void
    {
        $this->backfillPosts();
        $this->backfillExperiences();
        $this->refreshHashtagCounts();
    }

    public function down(): void
    {
        // Removes only rows created by this migration; hand-written postcards
        // have both legacy columns NULL and are untouched.
        DB::table('postcards')
            ->whereNotNull('legacy_post_id')
            ->orWhereNotNull('legacy_experience_id')
            ->delete();
    }

    private function backfillPosts(): void
    {
        if (! Schema::hasTable('posts') || ! Schema::hasTable('post_media')) {
            return;
        }

        DB::table('posts')->orderBy('id')->chunkById(200, function ($posts): void {
            foreach ($posts as $post) {
                if (DB::table('postcards')->where('legacy_post_id', $post->id)->exists()) {
                    continue;
                }

                $publishedAt = $post->published_at ?: $post->created_at;

                $postcardId = DB::table('postcards')->insertGetId([
                    'user_id' => $post->user_id,
                    'event_id' => $post->event_id,
                    'place_id' => null,
                    'kind' => 'postcard',
                    'caption' => $post->caption,
                    'privacy' => $post->privacy ?: 'public',
                    'is_recap' => (bool) $post->is_recap,
                    'verified_attendance' => false,
                    'location' => null,
                    'published_at' => $publishedAt,
                    'expires_at' => $post->expires_at,
                    'legacy_post_id' => $post->id,
                    'legacy_experience_id' => null,
                    'created_at' => $post->created_at,
                    'updated_at' => $post->updated_at,
                    'deleted_at' => $post->deleted_at,
                ]);

                foreach (DB::table('post_media')->where('post_id', $post->id)->orderBy('order')->get() as $media) {
                    DB::table('postcard_media')->insert([
                        'postcard_id' => $postcardId,
                        'path' => $media->path,
                        'type' => $media->type ?: 'image',
                        'order' => (int) $media->order,
                        'created_at' => $media->created_at,
                        'updated_at' => $media->updated_at,
                    ]);
                }

                foreach (DB::table('post_likes')->where('post_id', $post->id)->get() as $like) {
                    DB::table('postcard_likes')->insertOrIgnore([
                        'postcard_id' => $postcardId,
                        'user_id' => $like->user_id,
                        'created_at' => $like->created_at,
                        'updated_at' => $like->updated_at,
                    ]);
                }

                $this->backfillComments($postcardId, 'post_comments', 'post_id', $post->id);

                if (Schema::hasTable('post_hashtag')) {
                    foreach (DB::table('post_hashtag')->where('post_id', $post->id)->pluck('hashtag_id') as $hashtagId) {
                        DB::table('hashtag_postcard')->insertOrIgnore([
                            'postcard_id' => $postcardId,
                            'hashtag_id' => $hashtagId,
                        ]);
                    }
                }

                if (Schema::hasTable('reposts')) {
                    foreach (DB::table('reposts')->where('post_id', $post->id)->get() as $repost) {
                        DB::table('postcard_reposts')->insertOrIgnore([
                            'postcard_id' => $postcardId,
                            'user_id' => $repost->user_id,
                            'expires_at' => $repost->expires_at,
                            'created_at' => $repost->created_at,
                            'updated_at' => $repost->updated_at,
                        ]);
                    }
                }
            }
        });
    }

    private function backfillExperiences(): void
    {
        if (! Schema::hasTable('experiences')) {
            return;
        }

        DB::table('experiences')->orderBy('id')->chunkById(200, function ($experiences): void {
            foreach ($experiences as $experience) {
                if (DB::table('postcards')->where('legacy_experience_id', $experience->id)->exists()) {
                    continue;
                }

                $postcardId = DB::table('postcards')->insertGetId([
                    'user_id' => $experience->user_id,
                    'event_id' => null,
                    'place_id' => null,
                    'kind' => 'experience',
                    'caption' => $experience->caption,
                    'privacy' => 'public',
                    'is_recap' => false,
                    'verified_attendance' => false,
                    'location' => null,
                    'published_at' => $experience->created_at,
                    'expires_at' => $experience->expires_at,
                    'legacy_post_id' => null,
                    'legacy_experience_id' => $experience->id,
                    'created_at' => $experience->created_at,
                    'updated_at' => $experience->updated_at,
                    'deleted_at' => null,
                ]);

                if (! empty($experience->media_path)) {
                    DB::table('postcard_media')->insert([
                        'postcard_id' => $postcardId,
                        'path' => $experience->media_path,
                        'type' => $experience->media_type ?: 'image',
                        'order' => 0,
                        'created_at' => $experience->created_at,
                        'updated_at' => $experience->updated_at,
                    ]);
                }

                if (Schema::hasTable('experience_views')) {
                    foreach (DB::table('experience_views')->where('experience_id', $experience->id)->get() as $view) {
                        DB::table('postcard_views')->insertOrIgnore([
                            'postcard_id' => $postcardId,
                            'user_id' => $view->user_id,
                            'viewed_at' => $view->viewed_at,
                            'created_at' => $view->created_at,
                            'updated_at' => $view->updated_at,
                        ]);
                    }
                }
            }
        });
    }

    private function backfillComments(int $postcardId, string $table, string $foreignKey, int $legacyId): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $idMap = [];

        foreach (DB::table($table)->where($foreignKey, $legacyId)->orderBy('id')->get() as $comment) {
            $parentId = $comment->parent_id ? ($idMap[$comment->parent_id] ?? null) : null;

            $newId = DB::table('postcard_comments')->insertGetId([
                'postcard_id' => $postcardId,
                'user_id' => $comment->user_id,
                'parent_id' => $parentId,
                'comment' => $comment->comment,
                'created_at' => $comment->created_at,
                'updated_at' => $comment->updated_at,
            ]);

            $idMap[$comment->id] = $newId;
        }
    }

    private function refreshHashtagCounts(): void
    {
        if (! Schema::hasTable('hashtags')) {
            return;
        }

        DB::table('hashtags')->orderBy('id')->chunkById(200, function ($hashtags): void {
            foreach ($hashtags as $hashtag) {
                $count = DB::table('hashtag_postcard')
                    ->join('postcards', 'postcards.id', '=', 'hashtag_postcard.postcard_id')
                    ->where('hashtag_postcard.hashtag_id', $hashtag->id)
                    ->whereNull('postcards.deleted_at')
                    ->count();

                DB::table('hashtags')->where('id', $hashtag->id)->update(['usages_count' => $count]);
            }
        });
    }
};
