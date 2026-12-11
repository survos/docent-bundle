<?php

declare(strict_types=1);

namespace Survos\DocentBundle\Timeline;

use Survos\Otio\RationalTime;
use Survos\Otio\Timeline;
use Survos\Otio\TimeRange;

/**
 * A story-contract (story.v1) document as an OTIO timeline: a title card, one clip per shot of each media
 * block, chapter cards for `section` blocks, rolling credits.
 *
 * A/B rolled so photos dissolve into each other. Each block's narration is its closed caption;
 * when a block has been voiced (meta.voice: src, seconds, voice), a Narration audio track carries
 * it and the scene lasts as long as its audio, otherwise it is held long enough to read. Photos get
 * a Ken Burns move, cycling through a few directions so consecutive clips don't drift the same way.
 * Clip targets are the story's own resource refs; resolver() turns them into image URLs.
 *
 * Presentation hints live under metadata.survos (otio-bundle's profile, version 1).
 */
final class StoryTimeline
{
    private const int FPS = 30;
    private const float READING_WORDS_PER_SECOND = 2.6;
    private const float MIN_SECONDS = 6.0;
    private const float MAX_SECONDS = 16.0;
    private const float TITLE_SECONDS = 8.0;
    /** A chapter card: room for music to settle and the heading to be read. */
    private const float CHAPTER_SECONDS = 5.5;
    private const float CREDITS_SECONDS = 12.0;
    /** Roll speed: seconds per credit line, slow enough to read. */
    private const float CREDIT_LINE_SECONDS = 0.9;

    /** Seconds two neighbouring clips overlap while one dissolves into the next. */
    private const float CROSSFADE_SECONDS = 1.2;
    /** Silence before a scene's narration starts, and after it ends (the next dissolve sits in it). */
    private const float VOICE_LEAD = 0.8;
    private const float VOICE_TAIL = 1.6;
    /** Clip target prefix for narration audio; the rest of the target is the audio URL. */
    private const string VOICE_TARGET = 'narration:';
    /** How long a clipping scene's pull quote stays up, fade-in included, before the next scene dissolves in. */
    private const float PULL_QUOTE_SECONDS = 4.0;
    /** Shortest a shot within a scene may stay up; a shorter one is dropped. */
    private const float MIN_SHOT_SECONDS = 2.5;
    /** How long a picture placed after a scene's last line holds once the narration has ended. */
    private const float TRAILING_SHOT_SECONDS = 3.0;
    /** Longest block body played as narration; longer source text is excerpted. */
    private const int NARRATION_MAX_WORDS = 45;

    /** Push-ins, pull-outs and pans; positions are percentages, scale 1–3. */
    private const array MOTIONS = [
        ['fromScale' => 1.0, 'toScale' => 1.28, 'fromX' => 50, 'toX' => 50, 'fromY' => 50, 'toY' => 38],
        ['fromScale' => 1.3, 'toScale' => 1.12, 'fromX' => 30, 'toX' => 68, 'fromY' => 50, 'toY' => 50],
        ['fromScale' => 1.08, 'toScale' => 1.35, 'fromX' => 66, 'toX' => 40, 'fromY' => 40, 'toY' => 58],
        ['fromScale' => 1.32, 'toScale' => 1.0, 'fromX' => 50, 'toX' => 50, 'fromY' => 30, 'toY' => 55],
        ['fromScale' => 1.15, 'toScale' => 1.3, 'fromX' => 70, 'toX' => 30, 'fromY' => 55, 'toY' => 45],
    ];

    /**
     * The camera move for a picture. A picture with faces (resource `faces`: boxes [left, top, right, bottom]
     * as fractions of the image) is framed on them: the move anchors on the faces' centre, so they stay in
     * the frame, and zooms no further than keeps every face in view. Push in on even shots, ease out on odd
     * ones. A picture without faces takes the next of the stock moves.
     *
     * The script can direct the shot instead, with the picture line's notes: focus=x,y (percent of the image
     * from its top left) aims the camera, and move= (push-in, pull-out, pan-left/right, tilt-up/down, hold, at
     * /slow, /med or /fast) says how it moves. Either alone works: focus without a move pushes in or eases out
     * as faces do; a move without focus aims at the faces, or the centre.
     *
     * @param array<string, mixed>                 $resource
     * @param array{move?: string, focus?: string} $direction
     *
     * @return array{fromScale: float, toScale: float, fromX: float, toX: float, fromY: float, toY: float}
     */
    public static function motion(array $resource, int $i, array $direction = []): array
    {
        $faces = array_values(array_filter(
            (array) ($resource['faces'] ?? []),
            static fn ($f): bool => \is_array($f) && 4 === \count($f),
        ));
        if (isset($direction['move']) || isset($direction['focus'])) {
            return self::directed($faces, $i, (string) ($direction['move'] ?? ''), (string) ($direction['focus'] ?? ''));
        }
        if ([] === $faces) {
            return self::MOTIONS[$i % \count(self::MOTIONS)];
        }
        $left = min(array_column($faces, 0));
        $top = min(array_column($faces, 1));
        $right = max(array_column($faces, 2));
        $bottom = max(array_column($faces, 3));
        $x = round(100 * ($left + $right) / 2, 1);
        $y = round(100 * ($top + $bottom) / 2, 1);
        // Scaling by s about the faces' centre shows 1/s of the frame: keep the faces plus a margin inside it.
        $span = max($right - $left, $bottom - $top, 0.01);
        $zoom = round(max(1.06, min(1.4, 0.8 / $span)), 2);
        [$from, $to] = 0 === $i % 2 ? [1.0, $zoom] : [$zoom, 1.0];

        return ['fromScale' => $from, 'toScale' => $to, 'fromX' => $x, 'toX' => $x, 'fromY' => $y, 'toY' => $y];
    }

    /** How far each speed zooms. */
    private const SPEEDS = ['slow' => 1.12, 'med' => 1.25, 'fast' => 1.4];

    /**
     * A move the script directs (see motion()).
     *
     * @param list<array> $faces
     *
     * @return array{fromScale: float, toScale: float, fromX: float, toX: float, fromY: float, toY: float}
     */
    private static function directed(array $faces, int $i, string $move, string $focus): array
    {
        if (1 === preg_match('/^(\d+(?:\.\d+)?),(\d+(?:\.\d+)?)$/', $focus, $m)) {
            [$x, $y] = [min(100.0, (float) $m[1]), min(100.0, (float) $m[2])];
        } elseif ([] !== $faces) {
            $x = 100 * (min(array_column($faces, 0)) + max(array_column($faces, 2))) / 2;
            $y = 100 * (min(array_column($faces, 1)) + max(array_column($faces, 3))) / 2;
        } else {
            [$x, $y] = [50.0, 50.0];
        }
        [$x, $y] = [round($x, 1), round($y, 1)];
        [$kind, $speed] = array_pad(explode('/', $move, 2), 2, 'med');
        $zoom = self::SPEEDS[$speed] ?? self::SPEEDS['med'];
        // A pan or tilt travels this far either side of the focus, in percent of the image.
        $travel = round(60 * ($zoom - 1), 1);

        return match ($kind) {
            'hold' => ['fromScale' => 1.0, 'toScale' => 1.0, 'fromX' => $x, 'toX' => $x, 'fromY' => $y, 'toY' => $y],
            'push-in' => ['fromScale' => 1.0, 'toScale' => $zoom, 'fromX' => $x, 'toX' => $x, 'fromY' => $y, 'toY' => $y],
            'pull-out' => ['fromScale' => $zoom, 'toScale' => 1.0, 'fromX' => $x, 'toX' => $x, 'fromY' => $y, 'toY' => $y],
            'pan-left' => ['fromScale' => $zoom, 'toScale' => $zoom, 'fromX' => min(100, $x + $travel), 'toX' => max(0, $x - $travel), 'fromY' => $y, 'toY' => $y],
            'pan-right' => ['fromScale' => $zoom, 'toScale' => $zoom, 'fromX' => max(0, $x - $travel), 'toX' => min(100, $x + $travel), 'fromY' => $y, 'toY' => $y],
            'tilt-up' => ['fromScale' => $zoom, 'toScale' => $zoom, 'fromX' => $x, 'toX' => $x, 'fromY' => min(100, $y + $travel), 'toY' => max(0, $y - $travel)],
            'tilt-down' => ['fromScale' => $zoom, 'toScale' => $zoom, 'fromX' => $x, 'toX' => $x, 'fromY' => max(0, $y - $travel), 'toY' => min(100, $y + $travel)],
            // Focus alone: push in on even shots, ease out on odd ones, as with faces.
            default => 0 === $i % 2
                ? ['fromScale' => 1.0, 'toScale' => $zoom, 'fromX' => $x, 'toX' => $x, 'fromY' => $y, 'toY' => $y]
                : ['fromScale' => $zoom, 'toScale' => 1.0, 'fromX' => $x, 'toX' => $x, 'fromY' => $y, 'toY' => $y],
        };
    }

    /** @param array<string, mixed> $story a served story.v1 document, resources filled */
    public function timeline(array $story): Timeline
    {
        $clips = [];
        $mediaBlocks = array_values(array_filter(
            $story['blocks'] ?? [],
            static fn (array $block) => self::filmable($story, $block),
        ));
        if ([] === $mediaBlocks) {
            throw new \DomainException(sprintf('Story "%s" has no media blocks to film.', $story['id']));
        }

        // The title and credits play over a picture: the first and last that is not a map, whose `image` is data.
        $pictures = array_values(array_filter($mediaBlocks, static fn (array $b): bool => 'map' !== ($story['resources'][$b['media'][0]['ref']]['type'] ?? null))) ?: $mediaBlocks;
        $first = $pictures[0]['media'][0]['ref'];
        $clips[] = $this->clip($story['title'], $first, self::TITLE_SECONDS, [
            'layout' => 'title',
            'eyebrow' => $story['subtitle'] ?? '',
            'caption' => $story['dek'] ?? '',
            'motion' => self::motion($story['resources'][$first] ?? [], 0),
        ]);

        $i = 0;
        $chapter = 0;
        $pending = null;
        foreach ($story['blocks'] ?? [] as $block) {
            // A `section` block opens a chapter: its card plays over the chapter's first photo.
            if (($block['type'] ?? null) === 'section') {
                $pending = (string) ($block['title'] ?? '');
                continue;
            }
            // A stop without a picture cannot be filmed; skip it rather than fail the whole movie.
            if (!self::filmable($story, $block)) {
                continue;
            }
            $voice = $block['meta']['voice'] ?? null;
            $shots = null !== $voice ? self::shots($story, $block, (float) $voice['seconds']) : [];
            if ([] === $shots) {
                $shots = [['ref' => $block['media'][0]['ref'], 'at' => 0.0, 'clipping' => true]];
            }
            if (null !== $pending) {
                $clips[] = $this->clip($pending, $shots[0]['ref'], self::CHAPTER_SECONDS, [
                    'layout' => 'title',
                    'eyebrow' => 'Chapter '.++$chapter,
                    'motion' => self::motion($story['resources'][$shots[0]['ref']] ?? [], $i),
                ]);
                $pending = null;
            }
            $body = self::excerpt(trim(strip_tags((string) ($block['body'] ?? ''))));
            // A voiced scene lasts as long as its narration, plus a breath before and after.
            $total = null !== $voice ? round($voice['seconds'] + self::VOICE_LEAD + self::VOICE_TAIL, 2) : $this->readingSeconds($body);
            $cues = null !== $voice && \is_array($c = $block['meta']['cues'] ?? null) ? array_values($c) : [];
            $clipping = null !== $voice && \is_array($c = $block['meta']['clipping'] ?? null) ? $c : null;
            if (null !== $voice && end($shots)['at'] >= (float) $voice['seconds'] && \count($shots) > 1) {
                $total += self::TRAILING_SHOT_SECONDS;
            }

            // A scene shows its shots in script order. Each shot after the first dissolves in as the line it
            // sits above begins (half the dissolve before, half after). The scene's narration is one recording,
            // carried by the first shot, so cutting between shots never moves the voice.
            $last = \count($shots) - 1;
            foreach ($shots as $n => $shot) {
                // Where this clip starts and ends, in seconds from the scene's start.
                $offset = 0 === $n ? 0.0 : self::VOICE_LEAD + $shot['at'] - self::CROSSFADE_SECONDS / 2;
                $end = $n < $last ? self::VOICE_LEAD + $shots[$n + 1]['at'] + self::CROSSFADE_SECONDS / 2 : $total;
                $ref = $shot['ref'];
                $scene = [
                    // A lower third names the scene and its year; the narration plays as closed captions.
                    // Contributors roll at the end.
                    'layout' => 'lower-third',
                    // The picture's date, as precise as its resource knows it ("Jan. 1940", "Feb. 4, 1965").
                    'eyebrow' => self::dateLabel($story['resources'][$ref] ?? []),
                    'caption' => $body,
                    'motion' => self::motion($story['resources'][$ref] ?? [], ++$i, $shot['direction'] ?? []),
                ];
                // Closed captions timed to the recording (meta.cues: text, start, end in seconds of narration)
                // play in place of the caption split evenly over the scene: the ones under this shot, on its clock.
                $shift = self::VOICE_LEAD - $offset;
                $seconds = $end - $offset;
                $mine = array_values(array_filter($cues, static fn (array $c): bool => (float) $c['end'] + $shift > 0 && (float) $c['start'] + $shift < $seconds));
                if ([] !== $mine) {
                    $scene['cues'] = array_map(static fn (array $c): array => [
                        'text' => (string) $c['text'],
                        'start' => round(max(0.0, (float) $c['start'] + $shift), 2),
                        'end' => round((float) $c['end'] + $shift, 2),
                    ], $mine);
                }
                // A newspaper clipping (meta.clipping: boxes on the page, cues in seconds of narration) belongs to
                // the shot that carries the quote, and gets otio-bundle's `clipping` layout on that shot's clock.
                if (null !== $clipping && $shot['clipping']) {
                    $moved = self::shiftCues($clipping, $shift);
                    // Hold the scene's last shot until the pull quote has been up long enough to read.
                    $held = $n === $last && isset($moved['pullAt'])
                        ? max($seconds, $moved['pullAt'] + self::PULL_QUOTE_SECONDS + self::CROSSFADE_SECONDS)
                        : $seconds;
                    // Cues timed to an earlier recording, or to lines under another shot, would fall outside this
                    // shot: show the page without its highlights rather than fail the whole film.
                    if (self::cuesWithin($moved, $held)) {
                        $scene = ['layout' => 'clipping', 'clipping' => $moved] + $scene;
                        $seconds = $held;
                    }
                }
                // A map (a resource of type `map` with its settings in `map`) plays as otio-bundle's `map` layout:
                // counties, a dot per named county, and a year counter over the shot.
                if (null !== $map = self::mapScene($story['resources'][$ref] ?? [])) {
                    $scene = ['layout' => 'map', 'map' => $map] + $scene;
                }
                $clips[] = $this->clip($block['title'] ?? '', $ref, round($seconds, 2), $scene, 0 === $n ? $voice : null);
            }
        }

        $roll = $this->creditRoll($story, $mediaBlocks);
        $clips[] = $this->clip($story['title'], end($pictures)['media'][0]['ref'], $roll['seconds'], [
            'layout' => 'credits',
            'eyebrow' => 'Credits',
            'caption' => $roll['text'],
            'roll' => $roll['roll'],
            'motion' => ['fromScale' => 1.1, 'toScale' => 1.0, 'fromX' => 50, 'toX' => 50, 'fromY' => 50, 'toY' => 50],
        ]);

        return Timeline::fromJson(json_encode([
            'OTIO_SCHEMA' => 'Timeline.1',
            'name' => $story['title'],
            'metadata' => [
                'survos' => ['version' => 1, 'fps' => self::FPS, 'width' => 1280, 'height' => 720, 'fadeInSeconds' => 1.5, 'fadeOutSeconds' => 2.0],
                'story' => ['id' => $story['id'], 'status' => $story['status'] ?? null],
            ],
            'tracks' => [
                'OTIO_SCHEMA' => 'Stack.1', 'name' => 'tracks', 'metadata' => (object) [], 'effects' => [],
                'children' => $this->dissolve($clips),
            ],
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }

    /**
     * A voiced block's shots in script order: each picture a line places (lines[].media) and the second of narration
     * it comes in at, the start of the first voiced line after it (meta.voice.parts: line, start). A picture after
     * the last voiced line comes in as the narration ends and holds for a beat; of two pictures placed before the
     * same line only the later one is shown. A shot shorter than MIN_SHOT_SECONDS is dropped, so pictures never
     * flicker. `clipping` marks the shot that carries the block's quote (a media entry with `quote`), which
     * meta.clipping's boxes belong to.
     *
     * Empty when the block's lines place no pictures: the caller falls back to the block's first picture.
     *
     * @param array<string, mixed> $story
     * @param array<string, mixed> $block
     *
     * @return list<array{ref: string, at: float, clipping: bool}>
     */
    private static function shots(array $story, array $block, float $voiceSeconds): array
    {
        $starts = [];
        foreach ($block['meta']['voice']['parts'] ?? [] as $part) {
            $id = $part['line'] ?? $part['id'] ?? null;
            if (null !== $id && isset($part['start'])) {
                $starts[(string) $id] = (float) $part['start'];
            }
        }
        $quoted = [];
        foreach ($block['media'] ?? [] as $media) {
            if (isset($media['ref'], $media['quote'])) {
                $quoted[$media['ref']] = true;
            }
        }

        $shots = [];
        $waiting = null;
        $direction = [];
        foreach ($block['lines'] ?? [] as $line) {
            foreach ((array) ($line['media'] ?? []) as $ref) {
                $ref = \is_array($ref) ? ($ref['ref'] ?? null) : $ref;
                if (\is_string($ref) && self::hasImage($story, $ref)) {
                    $waiting = $ref;
                    // The picture line's camera notes (move=, focus=) direct its shot.
                    $direction = array_intersect_key((array) ($line['direction'] ?? []), ['move' => true, 'focus' => true]);
                }
            }
            if (null !== $waiting && isset($starts[(string) ($line['id'] ?? '')])) {
                $shots[] = ['ref' => $waiting, 'at' => [] === $shots ? 0.0 : $starts[(string) $line['id']], 'clipping' => isset($quoted[$waiting]), 'direction' => $direction];
                $waiting = null;
            }
        }
        if (null !== $waiting) {
            $shots[] = ['ref' => $waiting, 'at' => [] === $shots ? 0.0 : $voiceSeconds, 'clipping' => isset($quoted[$waiting]), 'direction' => $direction];
        }

        // Drop shots too short to register; the one before holds instead.
        $kept = [];
        foreach ($shots as $n => $shot) {
            $next = $shots[$n + 1]['at'] ?? $voiceSeconds + self::VOICE_TAIL + self::TRAILING_SHOT_SECONDS;
            if ([] === $kept || $next - $shot['at'] >= self::MIN_SHOT_SECONDS) {
                $kept[] = $shot;
            }
        }
        if ([] !== $kept && !\in_array(true, array_column($kept, 'clipping'), true)) {
            $kept[0]['clipping'] = true;
        }

        return $kept;
    }

    /**
     * A map resource's player settings: `image` is the county shapes (us-atlas TopoJSON) and `map` holds what to
     * draw: `area` and `fit` (FIPS prefixes), `counties` (FIPS, or {fips, label, side, values}), the census `years`,
     * `data` (a county-population/1 file), and optionally `places` ({name, lon, lat}), `title`, `palette`, and
     * `from` and `to`, the seconds of the shot the counter starts and ends at, `style` (density, the default, or
     * proportional) and `perDot` (people per dot; a county may carry its own).
     * Null when the resource is not a map.
     *
     * @param array<string, mixed> $resource
     *
     * @return array<string, mixed>|null
     */
    public static function mapScene(array $resource): ?array
    {
        $map = $resource['map'] ?? null;
        $shapes = $resource['image'] ?? $resource['url'] ?? null;
        if ('map' !== ($resource['type'] ?? null) || !\is_array($map) || !\is_string($shapes)) {
            return null;
        }
        $fips = static fn (mixed $v): array => array_values(array_map('strval', (array) $v));

        return array_filter([
            'shapes' => ['url' => $shapes],
            'data' => \is_string($map['data'] ?? null) ? ['url' => $map['data']] : null,
            'area' => $fips($map['area'] ?? []),
            'fit' => isset($map['fit']) ? $fips($map['fit']) : null,
            'counties' => array_values(array_map(
                static fn (mixed $c): array => \is_array($c) ? ['fips' => (string) ($c['fips'] ?? '')] + $c : ['fips' => (string) $c],
                (array) ($map['counties'] ?? []),
            )),
            'years' => array_values(array_map('intval', (array) ($map['years'] ?? []))),
            'places' => $map['places'] ?? null,
            'style' => $map['style'] ?? null,
            'perDot' => is_numeric($map['perDot'] ?? null) ? (float) $map['perDot'] : null,
            'from' => is_numeric($map['from'] ?? null) ? (float) $map['from'] : null,
            'to' => is_numeric($map['to'] ?? null) ? (float) $map['to'] : null,
            'title' => $map['title'] ?? null,
            'palette' => $map['palette'] ?? null,
        ], static fn (mixed $v): bool => null !== $v);
    }

    /**
     * True when every time in a clipping (headline, quote lines, pull quote, speaker) falls within a clip of $seconds.
     *
     * @param array<string, mixed> $clipping
     */
    private static function cuesWithin(array $clipping, float $seconds): bool
    {
        $times = array_filter([
            $clipping['headlineAt'] ?? null,
            $clipping['pullAt'] ?? null,
            $clipping['speaker']['at'] ?? null,
            $clipping['speaker']['end'] ?? null,
            ...array_merge(...array_map(static fn (array $l): array => [$l['start'] ?? null, $l['end'] ?? null], $clipping['lines'] ?? [])),
        ], static fn (mixed $t): bool => null !== $t);
        foreach ($times as $t) {
            if ((float) $t < 0 || (float) $t > $seconds) {
                return false;
            }
        }

        return true;
    }

    private const array MONTHS = ['Jan.', 'Feb.', 'March', 'April', 'May', 'June', 'July', 'Aug.', 'Sept.', 'Oct.', 'Nov.', 'Dec.'];

    /**
     * A picture's date for the screen, at the precision its resource gives (`when`: start, precision): "Feb. 4, 1965"
     * for a day, "Jan. 1940" for a month, "1940" for a year, "c. 1940" when circa. Falls back to `year`; empty
     * when the date is unknown.
     *
     * @param array<string, mixed> $resource
     */
    public static function dateLabel(array $resource): string
    {
        $when = \is_array($resource['when'] ?? null) ? $resource['when'] : [];
        if (isset($when['label']) && '' !== (string) $when['label']) {
            return (string) $when['label'];
        }
        $start = (string) ($when['start'] ?? $resource['year'] ?? '');
        if (1 !== preg_match('/^(\d{4})(?:-(\d{2}))?(?:-(\d{2}))?/', $start, $m)) {
            return '';
        }
        $month = isset($m[2]) && '' !== $m[2] ? self::MONTHS[(int) $m[2] - 1] ?? null : null;
        $label = match (true) {
            null !== $month && isset($m[3]) && '' !== $m[3] => \sprintf('%s %d, %s', $month, (int) $m[3], $m[1]),
            null !== $month => "$month $m[1]",
            default => $m[1],
        };

        return ($when['circa'] ?? false) ? "c. $label" : $label;
    }

    /** @param array<string, mixed> $story */
    private static function hasImage(array $story, string $ref): bool
    {
        $resource = $story['resources'][$ref] ?? null;

        return null !== $resource && (isset($resource['image']) || isset($resource['thumb']));
    }

    /**
     * @param array<string, mixed> $clipping
     *
     * @return array<string, mixed>
     */
    private static function shiftCues(array $clipping, float $by): array
    {
        if (isset($clipping['headlineAt'])) {
            $clipping['headlineAt'] = round($clipping['headlineAt'] + $by, 2);
        }
        foreach ($clipping['lines'] ?? [] as $n => $line) {
            $clipping['lines'][$n]['start'] = round($line['start'] + $by, 2);
            $clipping['lines'][$n]['end'] = round($line['end'] + $by, 2);
        }
        if (isset($clipping['pullAt'])) {
            $clipping['pullAt'] = round($clipping['pullAt'] + $by, 2);
        }
        if (isset($clipping['speaker']['at'], $clipping['speaker']['end'])) {
            $clipping['speaker']['at'] = round($clipping['speaker']['at'] + $by, 2);
            $clipping['speaker']['end'] = round($clipping['speaker']['end'] + $by, 2);
        }

        return $clipping;
    }

    /**
     * Sequential clips as two alternating video tracks (A/B roll) that overlap by CROSSFADE_SECONDS.
     * The upper track (B) carries the dissolve: a B clip fades in over the A clip ending beneath it,
     * and fades out to reveal the next A clip.
     *
     * @param list<array<string, mixed>> $clips
     *
     * @return list<array<string, mixed>>
     */
    private function dissolve(array $clips): array
    {
        $tracks = [[], []];
        $ends = [0.0, 0.0];
        $voices = [];
        $start = 0.0;
        foreach ($clips as $i => $clip) {
            $roll = $i % 2;
            $seconds = $this->seconds($clip);
            if (1 === $roll) {
                $clip['metadata']['survos']['fadeInSeconds'] = self::CROSSFADE_SECONDS;
                if ($i < \count($clips) - 1) {
                    $clip['metadata']['survos']['fadeOutSeconds'] = self::CROSSFADE_SECONDS;
                }
            }
            if ($start > $ends[$roll]) {
                $tracks[$roll][] = [
                    'OTIO_SCHEMA' => 'Gap.1', 'name' => '', 'metadata' => (object) [], 'effects' => [],
                    'source_range' => $this->range($start - $ends[$roll]),
                ];
            }
            if (isset($clip['voice'])) {
                $voices[] = ['start' => $start + self::VOICE_LEAD, 'voice' => $clip['voice'], 'name' => $clip['name']];
                unset($clip['voice']);
            }
            $tracks[$roll][] = $clip;
            $ends[$roll] = $start + $seconds;
            $start += $seconds - self::CROSSFADE_SECONDS;
        }

        $track = static fn (string $name, string $kind, array $children) => [
            'OTIO_SCHEMA' => 'Track.1', 'name' => $name, 'kind' => $kind,
            'children' => $children, 'metadata' => (object) [], 'effects' => [],
        ];
        $result = [$track('A roll', 'Video', $tracks[0]), $track('B roll', 'Video', $tracks[1])];
        if ([] !== $voices) {
            $result[] = $track('Narration', 'Audio', $this->voiceTrack($voices));
        }

        return $result;
    }

    /**
     * Narration clips at their scenes' start times, gaps between.
     *
     * @param list<array{start: float, voice: array<string, mixed>, name: string}> $voices
     *
     * @return list<array<string, mixed>>
     */
    private function voiceTrack(array $voices): array
    {
        $children = [];
        $cursor = 0.0;
        foreach ($voices as $v) {
            if ($v['start'] > $cursor) {
                $children[] = ['OTIO_SCHEMA' => 'Gap.1', 'name' => '', 'metadata' => (object) [], 'effects' => [], 'source_range' => $this->range($v['start'] - $cursor)];
            }
            $children[] = [
                'OTIO_SCHEMA' => 'Clip.2',
                'name' => $v['name'].' ('.$v['voice']['voice'].')',
                'source_range' => $this->range($v['voice']['seconds']),
                'metadata' => ['survos' => []],
                'effects' => [], 'markers' => [], 'enabled' => true,
                'media_references' => ['DEFAULT_MEDIA' => [
                    'OTIO_SCHEMA' => 'ExternalReference.1', 'target_url' => self::VOICE_TARGET.$v['voice']['src'], 'metadata' => (object) [], 'available_range' => null,
                ]],
                'active_media_reference_key' => 'DEFAULT_MEDIA',
            ];
            // Frame-rounded, like the projector, so later clips don't drift.
            $cursor = $v['start'] + round($v['voice']['seconds'] * self::FPS) / self::FPS;
        }

        return $children;
    }

    /** @param array<string, mixed> $clip */
    private function seconds(array $clip): float
    {
        return $clip['source_range']->duration->value / self::FPS;
    }

    private function range(float $seconds): TimeRange
    {
        return new TimeRange(new RationalTime(0, self::FPS), new RationalTime(round($seconds * self::FPS), self::FPS));
    }

    /**
     * RemotionProjector's resolver: a clip target (folio row id) to the story resource's image.
     *
     * @param array<string, mixed> $story
     */
    public function resolver(array $story): callable
    {
        return static function (string $ref) use ($story): array {
            if (str_starts_with($ref, self::VOICE_TARGET)) {
                return ['id' => $ref, 'url' => substr($ref, \strlen(self::VOICE_TARGET)), 'kind' => 'audio'];
            }
            $resource = $story['resources'][$ref] ?? [];
            // Folio rows give a sized `image`; Curatescape stops only a full-size `thumb`.
            $url = $resource['image'] ?? $resource['thumb'] ?? throw new \DomainException(\sprintf('No image for "%s".', $ref));

            // Every picture carries its source and date on screen (the player's small credit line), so a 1940
            // photograph is never taken for the 1970s it may sit under. "Waverly Public Library" alone under a
            // drugstore read as the subject; with its date and the photographer it reads as a credit.
            // A drawing made after the picture (resource `drawn.url`): the player dissolves from the scan to it,
            // so the picture is first seen as the paper printed it.
            $drawn = \is_string($resource['drawn']['url'] ?? null) ? $resource['drawn']['url'] : null;

            return array_filter(['id' => $ref, 'url' => $url, 'kind' => 'image', 'credit' => self::sourceLine($resource), 'drawn' => $drawn]);
        };
    }

    /**
     * A picture's on-screen source line: who made it, where it is held, and when, from the resource's `by`,
     * `collection` and `year`: "Arthur Rothstein, Farm Security Administration · Library of Congress, 1940",
     * "Jed. Hotchkiss · Library of Congress, 1866". When `by` already names the collection and year, as a newspaper
     * citation does ("Rappahannock News, February 4, 1965, page 1"), it stands alone. Without a year or without any
     * source the picture gets no line: an undated credit is not shown rather than guessed.
     *
     * @param array<string, mixed> $resource
     */
    public static function sourceLine(array $resource): ?string
    {
        // A short credit written for the screen ("Arthur Rothstein, FSA") wins over one built from the fields.
        if ('' !== $byline = trim((string) ($resource['byline'] ?? ''))) {
            return $byline;
        }
        $by = trim((string) ($resource['by'] ?? ''));
        $collection = trim((string) ($resource['collection'] ?? ''));
        $year = trim((string) ($resource['year'] ?? $resource['when']['start'] ?? ''));
        if ('' === $year || ('' === $by && '' === $collection)) {
            return null;
        }
        $year = substr($year, 0, 4);
        $who = '' !== $collection && !str_contains($by, $collection)
            ? implode(' · ', array_filter([$by, $collection], static fn (string $v): bool => '' !== $v))
            : $by;

        return str_contains($who, $year) ? $who : "$who, $year";
    }

    /**
     * Rolling end credits, written to be read rather than generated: each maker is named once, not once per picture.
     *
     * - Photographs: grouped by collection, each photographer once with the years of their pictures. A picture's
     *   `by` is cut back to the maker ("Ray Dilley, Rappahannock News, March 6, 1975" is Ray Dilley); pictures with
     *   no named maker add "staff photographers". Newspaper pages are not listed here: the sources list them.
     * - From the {paper}: the story's sources that cite a newspaper ("Paper (Place), Month D, YYYY, page N: title"),
     *   one dated line each in date order, the paper named once in the heading, repeats and "(continued)" folded.
     * - Other sources: the rest, except a photograph's own catalogue record, already credited above.
     * - Rights: one note; a "used by permission" note is left out when Thanks already thanks that collection for it.
     * - Thanks: `meta.thanks`.
     *
     * `roll` is the structure otio-bundle's `credits` layout sets; `text` is the same roll as plain text, sections
     * separated by a blank line and headed by their first line, for players that only read the caption.
     *
     * @param array<string, mixed>       $story
     * @param list<array<string, mixed>> $mediaBlocks
     *
     * @return array{roll: list<array<string, mixed>>, text: string, seconds: float}
     */
    private function creditRoll(array $story, array $mediaBlocks): array
    {
        $refs = [];
        foreach ($mediaBlocks as $block) {
            foreach ($block['media'] ?? [] as $media) {
                if (isset($media['ref']) && self::hasImage($story, (string) $media['ref'])) {
                    $refs[(string) $media['ref']] = true;
                }
            }
        }
        $makers = $staff = $licences = $restricted = $openFrom = [];
        $open = false;
        foreach (array_keys($refs) as $ref) {
            $resource = $story['resources'][$ref] ?? [];
            $collection = trim((string) ($resource['collection'] ?? $resource['credit'] ?? ''));
            $rights = trim((string) ($resource['rights'] ?? ''));
            if ('' !== $rights) {
                if (preg_match('~\b(CC0|CC BY(?:-SA)?\s*[\d.]+)~i', $rights, $m)) {
                    $open = true;
                    $openFrom[$collection] = true;
                    $licences[strtoupper($m[1])] = strtoupper($m[1]);
                } elseif (preg_match('~public domain|no known restrictions~i', $rights)) {
                    $open = true;
                    $openFrom[$collection] = true;
                } else {
                    $restricted[$rights][$collection] = true;
                }
            }
            if (\in_array($resource['type'] ?? null, ['page', 'map'], true)) { // a page is a source, a map a graphic: neither is a photograph
                continue;
            }
            $maker = self::maker((string) ($resource['by'] ?? ''), $collection);
            $year = (string) ($resource['year'] ?? substr((string) ($resource['when']['start'] ?? ''), 0, 4));
            if ('' === $maker) {
                $staff[$collection] = true;
                $makers[$collection] ??= [];
                continue;
            }
            $makers[$collection][$maker][$year] = $year;
        }
        $roll = [];
        $groups = [];
        foreach ($makers as $collection => $byMaker) {
            $items = [];
            foreach ($byMaker as $maker => $years) {
                $years = array_filter($years);
                sort($years);
                $items[] = array_filter(['by' => $maker, 'when' => self::years($years)]);
            }
            // In the order they worked: by their first year.
            usort($items, static fn (array $a, array $b): int => ($a['when'] ?? '') <=> ($b['when'] ?? ''));
            if (isset($staff[$collection])) {
                $items[] = ['by' => [] === $items ? 'Staff photographers' : 'and staff photographers'];
            }
            $groups[] = array_filter(['name' => (string) $collection, 'items' => $items]);
        }
        if ([] !== $groups) {
            $roll[] = ['heading' => 'Photographs', 'groups' => $groups];
        }

        $papers = $others = [];
        $credited = array_merge(...array_map('array_keys', array_values($makers ?: [[]])));
        foreach (array_column($story['credits'] ?? [], 'label') as $label) {
            $label = (string) $label;
            if (preg_match('~^(?<paper>[^,(]+?)(?: \([^)]*\))?, (?<date>[A-Z][a-z]+ \d{1,2}, \d{4})(?:, page \d+)?: (?<title>.+)$~', $label, $m)) {
                $title = preg_replace('~\s*\(continued\)$~', '', trim($m['title']));
                $time = strtotime($m['date']) ?: 0;
                $papers[trim($m['paper'])][$time.'|'.$title] = ['when' => self::shortDate($m['date']), 'title' => $title, 'sort' => $time];
                continue;
            }
            foreach ($credited as $maker) {
                $name = explode(',', $maker)[0];
                if ('' !== $name && str_starts_with($label, $name)) {
                    continue 2;
                }
            }
            $others[] = $label;
        }
        foreach ($papers as $paper => $items) {
            uasort($items, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
            $roll[] = ['heading' => 'From the '.$paper, 'groups' => [['items' => array_values(array_map(
                static fn (array $i): array => ['when' => $i['when'], 'title' => $i['title']],
                $items,
            ))]]];
        }
        if ([] !== $others) {
            $roll[] = ['heading' => [] === $papers ? 'Sources' : 'Other sources', 'lines' => $others];
        }

        $thanks = array_values(array_filter((array) ($story['meta']['thanks'] ?? []), 'is_string'));
        $note = [];
        foreach ($restricted as $rights => $collections) {
            $names = array_filter(array_map('strval', array_keys($collections)));
            $thanked = [] !== array_filter($names, static fn (string $name): bool => [] !== array_filter(
                $thanks,
                static fn (string $line): bool => str_contains($line, $name) && str_contains(strtolower($line), 'permission'),
            ));
            if (!$thanked) {
                $note[] = rtrim($rights, '.').'.';
            }
        }
        if ($open) {
            sort($licences);
            $from = array_filter(array_map('strval', array_keys($openFrom)));
            $note[] = ([] === $restricted ? 'All pictures are' : ('' === ($list = self::andList($from)) ? 'The other pictures are' : "The $list pictures are")).' in the public domain'
                .([] === $licences ? '.' : ' or openly licensed ('.implode(', ', $licences).').');
        }
        if (\is_string($url = $story['meta']['assetsUrl'] ?? null) && '' !== $url) {
            $note[] = 'Every picture and source, with its licence: '.$url;
        }
        if ([] !== $note) {
            $roll[] = ['heading' => 'Rights', 'lines' => $note];
        }
        if ([] !== $thanks) {
            $roll[] = ['heading' => 'Thanks', 'lines' => $thanks];
        }

        $text = [];
        $lines = 0;
        foreach ($roll as $section) {
            $block = [$section['heading']];
            foreach ($section['groups'] ?? [] as $group) {
                if (isset($group['name'])) {
                    $block[] = $group['name'];
                }
                foreach ($group['items'] ?? [] as $item) {
                    $block[] = implode(' · ', array_filter([self::dated($item['when'] ?? null, $item['title'] ?? null), $item['by'] ?? null]));
                }
            }
            array_push($block, ...($section['lines'] ?? []));
            $text[] = implode("\n", $block);
            $lines += \count($block) + 2;
        }

        return [
            'roll' => $roll,
            'text' => implode("\n\n", $text),
            'seconds' => max(self::CREDITS_SECONDS, round($lines * self::CREDIT_LINE_SECONDS, 1)),
        ];
    }

    /**
     * Per-block narration diagnostics for the movie page: source length, the caption actually
     * played, whether it was excerpted, and how long it stays on screen.
     *
     * @param array<string, mixed> $story
     *
     * @return list<array{title: string, ref: string, sourceWords: int, narration: string, words: int, excerpted: bool, seconds: float, voice: ?string}>
     */
    public function narrationReport(array $story): array
    {
        $rows = [];
        foreach ($story['blocks'] ?? [] as $block) {
            if (!isset($block['media'][0]['ref'])) {
                continue;
            }
            $source = trim(strip_tags((string) ($block['body'] ?? '')));
            $narration = self::excerpt($source);
            $rows[] = [
                'title' => (string) ($block['title'] ?? ''),
                'ref' => $block['media'][0]['ref'],
                'sourceWords' => str_word_count($source),
                'narration' => $narration,
                'words' => str_word_count($narration),
                'excerpted' => $narration !== $source,
                // Voiced scenes: the audio's length and voice; otherwise the time held to read it.
                'seconds' => (float) ($block['meta']['voice']['seconds'] ?? $this->readingSeconds($narration)),
                'voice' => $block['meta']['voice']['voice'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * A media block whose resource has an image to show.
     *
     * @param array<string, mixed> $story
     * @param array<string, mixed> $block
     */
    private static function filmable(array $story, array $block): bool
    {
        $ref = $block['media'][0]['ref'] ?? null;
        $resource = null === $ref ? null : ($story['resources'][$ref] ?? null);

        return null !== $resource && (isset($resource['image']) || isset($resource['thumb']));
    }

    /**
     * True when every block's body is short enough to be read as narration as-is.
     *
     * @param array<string, mixed> $story
     */
    public static function isNarrated(array $story): bool
    {
        foreach ($story['blocks'] ?? [] as $block) {
            if (str_word_count(strip_tags((string) ($block['body'] ?? ''))) > self::NARRATION_MAX_WORDS) {
                return false;
            }
        }

        return true;
    }

    /** The maker in a `by` credit: "Ray Dilley, Rappahannock News, March 6, 1975" is Ray Dilley; the collection alone is no one. */
    private static function maker(string $by, string $collection): string
    {
        $by = trim($by);
        if ('' === $by || ('' !== $collection && str_starts_with($by, $collection))) {
            return '';
        }
        if ('' !== $collection && false !== $at = strpos($by, ', '.$collection)) {
            $by = substr($by, 0, $at);
        }

        return trim($by, ' ,');
    }

    /** @param array<string> $items "A", "A and B", "A, B and C". */
    private static function andList(array $items): string
    {
        $items = array_values($items);
        $last = array_pop($items);

        return null === $last ? '' : ([] === $items ? $last : implode(', ', $items).' and '.$last);
    }

    /** @param list<string> $years "1980", "1965, 1973" or "1972–1975" for a run of three or more. */
    private static function years(array $years): string
    {
        $years = array_values(array_unique($years));
        if (\count($years) >= 3) {
            return reset($years).'–'.end($years);
        }

        return implode(', ', $years);
    }

    /** "February 4, 1965" as "Feb. 4, 1965", the AP way (March to July in full). */
    private static function shortDate(string $date): string
    {
        return preg_replace(
            ['~^January~', '~^February~', '~^August~', '~^September~', '~^October~', '~^November~', '~^December~'],
            ['Jan.', 'Feb.', 'Aug.', 'Sept.', 'Oct.', 'Nov.', 'Dec.'],
            $date,
        ) ?? $date;
    }

    /**
     * Stand-in until a story is narrated: long source text (a Curatescape stop runs to pages)
     * is cut to its opening sentences, NARRATION_MAX_WORDS at most.
     */
    private static function excerpt(string $text): string
    {
        if (str_word_count($text) <= self::NARRATION_MAX_WORDS) {
            return $text;
        }
        $excerpt = '';
        foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [] as $sentence) {
            if ('' !== $excerpt && str_word_count($excerpt.' '.$sentence) > self::NARRATION_MAX_WORDS) {
                break;
            }
            $excerpt = trim($excerpt.' '.$sentence);
        }

        return str_word_count($excerpt) > self::NARRATION_MAX_WORDS
            ? implode(' ', \array_slice(preg_split('/\s+/u', $excerpt) ?: [], 0, self::NARRATION_MAX_WORDS)).'…'
            : $excerpt;
    }

    private static function dated(int|string|null $year, ?string $label): string
    {
        return implode(' · ', array_filter([(string) $year, (string) $label], static fn (string $v) => '' !== $v));
    }

    private function readingSeconds(string $text): float
    {
        $words = str_word_count($text);

        return round(min(self::MAX_SECONDS, max(self::MIN_SECONDS, $words / self::READING_WORDS_PER_SECOND + 2.0)), 1);
    }

    /**
     * @param array<string, mixed>      $survos
     * @param array<string, mixed>|null $voice
     *
     * @return array<string, mixed>
     */
    private function clip(string $name, string $ref, float $seconds, array $survos, ?array $voice = null): array
    {
        return array_filter(['voice' => $voice]) + [
            'OTIO_SCHEMA' => 'Clip.2',
            'name' => $name,
            'source_range' => $this->range($seconds),
            'metadata' => ['survos' => $survos + ['layout' => 'editorial']],
            'effects' => [], 'markers' => [], 'enabled' => true,
            'media_references' => ['DEFAULT_MEDIA' => [
                'OTIO_SCHEMA' => 'ExternalReference.1', 'target_url' => $ref, 'metadata' => (object) [], 'available_range' => null,
            ]],
            'active_media_reference_key' => 'DEFAULT_MEDIA',
        ];
    }
}
