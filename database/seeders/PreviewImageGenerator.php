<?php

namespace Database\Seeders;

class PreviewImageGenerator
{
    /**
     * Generates crisp, vibrant editorial preview posters/cards into storage/app/public/preview
     * using PHP GD, and returns a curated catalog of generated + verified existing high-res images.
     */
    public static function ensureAssets(): array
    {
        $publicRoot = storage_path('app/public');
        $previewDir = $publicRoot . DIRECTORY_SEPARATOR . 'preview';
        foreach (['preview', 'memories', 'places', 'pulse', 'posts', 'postcards'] as $dir) {
            $full = $publicRoot . DIRECTORY_SEPARATOR . $dir;
            if (!is_dir($full)) {
                @mkdir($full, 0775, true);
            }
        }

        $specs = [
            // Portrait 900x1200 (Events, Trends, Postcards, Moments, Memories, Pulse)
            ['file' => 'preview/afrobeats_mainstage.jpg', 'w' => 900, 'h' => 1200, 'c1' => [20, 8, 36], 'c2' => [255, 115, 15], 'accent' => [5, 223, 114], 'tag' => 'LIVE FESTIVAL', 'title' => 'KAMPALA AFROBEATS', 'sub' => 'KOLOLO AIRSTRIP · MAIN STAGE'],
            ['file' => 'preview/rooftop_golden_hour.jpg', 'w' => 900, 'h' => 1200, 'c1' => [38, 16, 10], 'c2' => [249, 115, 22], 'accent' => [253, 224, 71], 'tag' => 'ROOFTOP SESSIONS', 'title' => 'SUNSET GROOVES', 'sub' => 'NAKASERO SKY TERRACE'],
            ['file' => 'preview/lake_victoria_bonfire.jpg', 'w' => 900, 'h' => 1200, 'c1' => [6, 28, 34], 'c2' => [14, 165, 233], 'accent' => [255, 137, 4], 'tag' => 'BEACH PARTY', 'title' => 'MUNYONYO TIDES', 'sub' => 'LAKE VICTORIA WATERFRONT'],
            ['file' => 'preview/amapiano_warehouse.jpg', 'w' => 900, 'h' => 1200, 'c1' => [8, 22, 14], 'c2' => [5, 150, 105], 'accent' => [255, 137, 4], 'tag' => 'UNDERGROUND', 'title' => 'AMAPIANO BOILER', 'sub' => 'INDUSTRIAL AREA WAREHOUSE'],
            ['file' => 'preview/nyama_choma_fest.jpg', 'w' => 900, 'h' => 1200, 'c1' => [42, 12, 8], 'c2' => [220, 38, 38], 'accent' => [251, 191, 36], 'tag' => 'FOOD & CULTURE', 'title' => 'GRILL & CHILL FEST', 'sub' => 'UGANDA MUSEUM GARDENS'],
            ['file' => 'preview/nye_fireworks_gala.jpg', 'w' => 900, 'h' => 1200, 'c1' => [12, 10, 42], 'c2' => [124, 58, 237], 'accent' => [250, 204, 21], 'tag' => 'NEW YEAR EVE', 'title' => 'MIDNIGHT COUNTDOWN', 'sub' => 'SERENA BALLROOM & LAWN'],
            ['file' => 'preview/kampala_fashion_week.jpg', 'w' => 900, 'h' => 1200, 'c1' => [28, 12, 24], 'c2' => [219, 39, 119], 'accent' => [255, 137, 4], 'tag' => 'RUNWAY & STYLE', 'title' => 'AFRO FUTURE RUNWAY', 'sub' => 'ACACIA GALLERY PAVILION'],
            ['file' => 'preview/sunday_garden_brunch.jpg', 'w' => 900, 'h' => 1200, 'c1' => [6, 36, 22], 'c2' => [16, 185, 129], 'accent' => [253, 186, 116], 'tag' => 'SUNDAY BRUNCH', 'title' => 'BOTANICAL SOUNDS', 'sub' => 'BUGOLOBI GARDENS'],
            ['file' => 'preview/vinyl_jazz_lounge.jpg', 'w' => 900, 'h' => 1200, 'c1' => [24, 16, 10], 'c2' => [180, 83, 9], 'accent' => [254, 240, 138], 'tag' => 'LIVE JAZZ', 'title' => 'MIDNIGHT SAX & VINYL', 'sub' => 'KOLOLO COURTYARD'],
            ['file' => 'preview/comedy_roast_night.jpg', 'w' => 900, 'h' => 1200, 'c1' => [26, 10, 44], 'c2' => [234, 88, 12], 'accent' => [56, 189, 248], 'tag' => 'STAND-UP LIVE', 'title' => 'KAMPALA LAUGHS', 'sub' => 'NATIONAL THEATRE'],
            ['file' => 'preview/sunrise_wellness_run.jpg', 'w' => 900, 'h' => 1200, 'c1' => [6, 38, 36], 'c2' => [20, 184, 166], 'accent' => [255, 137, 4], 'tag' => 'WELLNESS CLUB', 'title' => 'SUNRISE RUN & MATCHA', 'sub' => 'MUYENGA HILLS'],
            ['file' => 'preview/tech_founders_mixer.jpg', 'w' => 900, 'h' => 1200, 'c1' => [10, 18, 38], 'c2' => [37, 99, 235], 'accent' => [5, 223, 114], 'tag' => 'NETWORKING', 'title' => 'CREATORS & FOUNDERS', 'sub' => 'NTINDA INNOVATION HUB'],
            // Landscape 1200x800 (Places & Venues)
            ['file' => 'preview/place_skyline_rooftop.jpg', 'w' => 1200, 'h' => 800, 'c1' => [14, 18, 34], 'c2' => [249, 115, 22], 'accent' => [5, 223, 114], 'tag' => 'ROOFTOP LOUNGE', 'title' => 'SKYLINE TERRACE', 'sub' => 'KOLOLO · KAMPALA'],
            ['file' => 'preview/place_emerald_courtyard.jpg', 'w' => 1200, 'h' => 800, 'c1' => [5, 28, 18], 'c2' => [16, 185, 129], 'accent' => [255, 137, 4], 'tag' => 'LIVE MUSIC GARDEN', 'title' => 'THE EMERALD YARD', 'sub' => 'BUGOLOBI · KAMPALA'],
            ['file' => 'preview/place_victoria_deck.jpg', 'w' => 1200, 'h' => 800, 'c1' => [7, 24, 38], 'c2' => [2, 132, 199], 'accent' => [251, 191, 36], 'tag' => 'WATERFRONT CLUB', 'title' => 'VICTORIA SUNSET DECK', 'sub' => 'MUNYONYO · KAMPALA'],
            ['file' => 'preview/place_acacia_vinyl.jpg', 'w' => 1200, 'h' => 800, 'c1' => [30, 14, 10], 'c2' => [217, 119, 6], 'accent' => [5, 223, 114], 'tag' => 'LISTENING BAR', 'title' => 'ACACIA VINYL & COFFEE', 'sub' => 'KISENYI / ACACIA AVE'],
            ['file' => 'preview/place_muyenga_bistro.jpg', 'w' => 1200, 'h' => 800, 'c1' => [26, 10, 26], 'c2' => [192, 38, 211], 'accent' => [255, 137, 4], 'tag' => 'DINING & COCKTAILS', 'title' => 'HILLTOP BISTRO', 'sub' => 'MUYENGA · KAMPALA'],
            ['file' => 'preview/place_art_atelier.jpg', 'w' => 1200, 'h' => 800, 'c1' => [16, 20, 28], 'c2' => [244, 63, 94], 'accent' => [250, 204, 21], 'tag' => 'ART & CULTURE', 'title' => 'KAMPALA ART ATELIER', 'sub' => 'NAKASERO · KAMPALA'],
        ];

        $generatedPortraits = [];
        $generatedLandscapes = [];

        if (extension_loaded('gd')) {
            foreach ($specs as $idx => $spec) {
                $target = $publicRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $spec['file']);
                if (!file_exists($target) || filesize($target) < 10000) {
                    self::renderArtCard($target, $spec, $idx);
                }
                if ($spec['w'] < $spec['h']) {
                    $generatedPortraits[] = $spec['file'];
                } else {
                    $generatedLandscapes[] = $spec['file'];
                }
            }
        }

        // Collect verified existing high-res photography (> 25KB) from storage/app/public
        $existingEvents = self::scanGoodImages($publicRoot, 'events', 25000);
        $existingTrends = self::scanGoodImages($publicRoot, 'trends', 25000);
        $existingProfiles = self::scanGoodImages($publicRoot, 'profile_pics', 20000);
        $existingOrganizers = self::scanGoodImages($publicRoot, 'organizers', 15000);
        $existingPostcards = self::scanGoodImages($publicRoot, 'postcards', 20000);
        $existingExperiences = self::scanGoodImages($publicRoot, 'experiences', 20000);

        return [
            'portraits' => array_values(array_unique(array_merge($generatedPortraits, $existingTrends, $existingEvents))),
            'event_posters' => array_values(array_unique(array_merge($generatedPortraits, $existingEvents))),
            'trend_photos' => array_values(array_unique(array_merge($existingTrends, $generatedPortraits))),
            'place_photos' => array_values(array_unique(array_merge($generatedLandscapes, $existingEvents))),
            'postcard_photos' => array_values(array_unique(array_merge($existingPostcards, $generatedPortraits, $existingTrends))),
            'memory_photos' => array_values(array_unique(array_merge($generatedPortraits, $existingTrends, $existingPostcards))),
            'experience_photos' => array_values(array_unique(array_merge($existingExperiences, $generatedPortraits, $existingTrends))),
            'profile_pics' => $existingProfiles,
            'organizer_logos' => array_values(array_unique(array_merge($existingOrganizers, $generatedLandscapes))),
        ];
    }

    private static function scanGoodImages(string $publicRoot, string $subdir, int $minBytes): array
    {
        $dir = $publicRoot . DIRECTORY_SEPARATOR . $subdir;
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (!preg_match('/\.(jpe?g|png|webp)$/i', $name)) {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_file($full) && filesize($full) >= $minBytes) {
                $files[] = $subdir . '/' . $name;
            }
        }
        sort($files);
        return $files;
    }

    private static function renderArtCard(string $target, array $spec, int $seed): void
    {
        $w = $spec['w'];
        $h = $spec['h'];
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, true);
        imagesavealpha($im, true);

        [$r1, $g1, $b1] = $spec['c1'];
        [$r2, $g2, $b2] = $spec['c2'];
        [$ra, $ga, $ba] = $spec['accent'];

        // Smooth vertical + diagonal rich gradient
        for ($y = 0; $y < $h; $y++) {
            $t = $y / max(1, $h - 1);
            // Deeper dark base at bottom for text contrast
            $blend = sin($t * M_PI * 0.85) * 0.78;
            $r = (int) max(0, min(255, $r1 * (1 - $blend) + $r2 * $blend));
            $g = (int) max(0, min(255, $g1 * (1 - $blend) + $g2 * $blend));
            $b = (int) max(0, min(255, $b1 * (1 - $blend) + $b2 * $blend));
            $col = imagecolorallocate($im, $r, $g, $b);
            imageline($im, 0, $y, $w, $y, $col);
        }

        // Layered stage glow / spotlight orbs & bokeh circles
        mt_srand(1000 + $seed * 97);
        for ($i = 0; $i < 16; $i++) {
            $cx = mt_rand((int)($w * 0.08), (int)($w * 0.92));
            $cy = mt_rand((int)($h * 0.08), (int)($h * 0.72));
            $rad = mt_rand((int)($w * 0.14), (int)($w * 0.48));
            $useAccent = ($i % 3 === 0);
            $cr = $useAccent ? $ra : $r2;
            $cg = $useAccent ? $ga : $g2;
            $cb = $useAccent ? $ba : $b2;
            $alpha = mt_rand(96, 118);
            $orb = imagecolorallocatealpha($im, $cr, $cg, $cb, $alpha);
            imagefilledellipse($im, $cx, $cy, $rad, $rad, $orb);
        }

        // Diagonal light beams from top corners
        for ($bIdx = 0; $bIdx < 5; $bIdx++) {
            $xStart = (int) ($w * (0.1 + $bIdx * 0.2));
            $beamColor = imagecolorallocatealpha($im, $ra, $ga, $ba, 114);
            $poly = [
                $xStart - 20, 0,
                $xStart + 30, 0,
                $xStart + 260, $h,
                $xStart + 80, $h,
            ];
            imagefilledpolygon($im, $poly, $beamColor);
        }

        // Crisp subtle bokeh highlights
        for ($k = 0; $k < 36; $k++) {
            $bx = mt_rand(20, $w - 20);
            $by = mt_rand(20, (int)($h * 0.8));
            $br = mt_rand(6, 26);
            $bokeh = imagecolorallocatealpha($im, 255, 255, 255, mt_rand(88, 118));
            imagefilledellipse($im, $bx, $by, $br, $br, $bokeh);
        }

        // Bottom dark cinematic vignette for crisp legibility
        for ($y = (int)($h * 0.45); $y < $h; $y++) {
            $p = ($y - $h * 0.45) / ($h * 0.55);
            $alpha = (int) max(18, min(127, 127 - $p * 100));
            $scrim = imagecolorallocatealpha($im, 4, 8, 12, $alpha);
            imageline($im, 0, $y, $w, $y, $scrim);
        }

        // Subtle framed accent border lines
        $borderCol = imagecolorallocatealpha($im, $ra, $ga, $ba, 80);
        imagerectangle($im, 28, 28, $w - 29, $h - 29, $borderCol);

        // Draw crisp editorial typography if Windows TTF fonts are available
        $fontBold = 'C:\\Windows\\Fonts\\segoeuib.ttf';
        $fontReg = 'C:\\Windows\\Fonts\\segoeui.ttf';
        if (file_exists($fontBold) && function_exists('imagettftext')) {
            $white = imagecolorallocate($im, 250, 250, 252);
            $accentCol = imagecolorallocate($im, $ra, $ga, $ba);
            $muted = imagecolorallocate($im, 210, 218, 230);
            $pillBg = imagecolorallocatealpha($im, 5, 10, 14, 40);

            // Top eyebrow badge
            imagefilledrectangle($im, 56, 60, 340, 108, $pillBg);
            imagerectangle($im, 56, 60, 340, 108, $accentCol);
            imagettftext($im, 16, 0, 76, 92, $accentCol, $fontBold, $spec['tag']);

            // Main headline near lower third
            $titleY = $h - 170;
            imagettftext($im, 44, 0, 58, $titleY, $white, $fontBold, $spec['title']);

            // Subtitle & Akavaako brand mark
            $subFont = file_exists($fontReg) ? $fontReg : $fontBold;
            imagettftext($im, 20, 0, 60, $titleY + 46, $muted, $subFont, $spec['sub']);

            // Accent underline bar
            imagefilledrectangle($im, 60, $titleY + 68, 210, $titleY + 74, $accentCol);
            imagettftext($im, 15, 0, 60, $h - 54, $accentCol, $fontBold, 'AKAVAAKO');
        }

        imagejpeg($im, $target, 88);
        imagedestroy($im);
    }
}
