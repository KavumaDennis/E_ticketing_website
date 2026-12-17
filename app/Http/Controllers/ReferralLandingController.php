<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventSquadDrop;
use App\Models\User;
use App\Services\Marketing\AttributionService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Public viral referral landing page (`GET /e/{event}?ref={code}&squad={code}`).
 *
 * Serves rich Open Graph metadata for WhatsApp, Instagram, X, and Telegram link
 * previews, logs the click attribution, and deep-links straight into Akavaako.
 */
class ReferralLandingController extends Controller
{
    public function show(Request $request, Event $event, AttributionService $attribution): Response
    {
        $ref = strtoupper(trim((string) $request->query('ref', '')));
        $squadCode = strtoupper(trim((string) $request->query('squad', '')));

        $promoter = $ref !== '' ? User::where('referral_code', $ref)->first() : null;
        $squad = $squadCode !== '' ? EventSquadDrop::where('code', $squadCode)->where('event_id', $event->id)->with('leader')->first() : null;

        if (! $promoter && $squad?->leader) {
            $promoter = $squad->leader;
            $ref = $promoter->ensureReferralCode();
        }

        if ($promoter) {
            $attribution->recordTouch(
                $event,
                $promoter,
                $squad ? 'squad' : 'link',
                $squad?->id,
                $request->user()
            );
        }

        $query = http_build_query(array_filter([
            'ref' => $ref ?: null,
            'squad' => $squad ? $squad->code : null,
        ]));

        $deepLink = 'akavaako://event/'.$event->id.($query ? '?'.$query : '');
        $title = e($event->event_name.' — Tickets on Akavaako');
        $subtitle = $squad
            ? e("Join {$squad->name} ({$squad->current_paid_count}/{$squad->target_size} locked in) and unlock +{$squad->perk_tokens_per_member} bonus tokens!")
            : ($promoter
                ? e(($promoter->first_name ?: $promoter->username)." invited you to {$event->event_name} at ".($event->venue ?: $event->location ?: 'Akavaako').'. Grab your ticket now!')
                : e($event->description ? \Illuminate\Support\Str::limit(strip_tags($event->description), 160) : "Get your tickets for {$event->event_name} on Akavaako."));
        $image = e($event->first_media_url);
        $canonical = e(url('/e/'.$event->id.($query ? '?'.$query : '')));
        $eventDate = e(optional($event->event_date)->format('D, M j, Y') ?: 'Upcoming');
        $venue = e($event->venue ?: $event->location ?: 'Akavaako Live');

        $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>{$title}</title>
  <meta property="og:type" content="website" />
  <meta property="og:title" content="{$title}" />
  <meta property="og:description" content="{$subtitle}" />
  <meta property="og:image" content="{$image}" />
  <meta property="og:url" content="{$canonical}" />
  <meta name="twitter:card" content="summary_large_image" />
  <meta name="twitter:title" content="{$title}" />
  <meta name="twitter:description" content="{$subtitle}" />
  <meta name="twitter:image" content="{$image}" />
  <style>
    body { margin:0; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background:#07150E; color:#fff; display:flex; min-height:100vh; align-items:center; justify-content:center; padding:20px; }
    .card { max-width:420px; width:100%; background:#0B1E14; border:1px solid rgba(5,223,114,0.28); border-radius:24px; overflow:hidden; box-shadow:0 24px 60px rgba(0,0,0,0.6); }
    .poster { width:100%; height:240px; object-fit:cover; display:block; background:#091710; }
    .body { padding:20px; }
    .pill { display:inline-block; background:rgba(5,223,114,0.16); color:#05df72; border:1px solid rgba(5,223,114,0.35); border-radius:999px; font-size:11px; font-weight:700; padding:4px 10px; letter-spacing:0.06em; text-transform:uppercase; }
    h1 { margin:12px 0 6px; font-size:24px; line-height:1.15; }
    p { margin:0 0 14px; color:rgba(255,255,255,0.78); font-size:14px; line-height:1.45; }
    .meta { font-size:12px; color:#FF8904; font-weight:600; margin-bottom:18px; }
    .cta { display:block; text-align:center; background:#05df72; color:#04120B; text-decoration:none; font-weight:800; padding:14px 18px; border-radius:999px; font-size:15px; }
  </style>
</head>
<body>
  <div class="card">
    <img class="poster" src="{$image}" alt="{$title}" />
    <div class="body">
      <span class="pill">Akavaako Official Invite</span>
      <h1>{$title}</h1>
      <div class="meta">{$eventDate} &middot; {$venue}</div>
      <p>{$subtitle}</p>
      <a class="cta" href="{$deepLink}">Open in Akavaako App</a>
    </div>
  </div>
</body>
</html>
HTML;

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
