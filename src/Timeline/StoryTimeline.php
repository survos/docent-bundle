<?php

declare(strict_types=1);

namespace Survos\DocentBundle\Timeline;

use Survos\Otio\RationalTime;
use Survos\Otio\Timeline;
use Survos\Otio\TimeRange;

/**
 * A story-contract (story.v1) document as an OTIO timeline: a title card, one clip per media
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

        $first = $mediaBlocks[0]['media'][0]['ref'];
        $clips[] = $this->clip($story['title'], $first, self::TITLE_SECONDS, [
            'layout' => 'title',
            'eyebrow' => $story['subtitle'] ?? '',
            'caption' => $story['dek'] ?? '',
            'motion' => self::MOTIONS[0],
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
            $ref = $block['media'][0]['ref'];
            if (null !== $pending) {
                $clips[] = $this->clip($pending, $ref, self::CHAPTER_SECONDS, [
                    'layout' => 'title',
                    'eyebrow' => 'Chapter '.++$chapter,
                    'motion' => self::MOTIONS[$i % \count(self::MOTIONS)],
                ]);
                $pending = null;
            }
            $body = self::excerpt(trim(strip_tags((string) ($block['body'] ?? ''))));
            $voice = $block['meta']['voice'] ?? null;
            // A voiced scene lasts as long as its narration, plus a breath before and after.
            $seconds = null !== $voice ? round($voice['seconds'] + self::VOICE_LEAD + self::VOICE_TAIL, 2) : $this->readingSeconds($body);
            $scene = [
                // A lower third names the scene and its year; the narration plays as closed captions.
                // Contributors roll at the end.
                'layout' => 'lower-third',
                'eyebrow' => (string) ($story['resources'][$ref]['year'] ?? ''),
                'caption' => $body,
                'motion' => self::MOTIONS[++$i % \count(self::MOTIONS)],
            ];
            // Closed captions timed to the recording (meta.cues: text, start, end in seconds of narration) play
            // in place of the caption split evenly over the scene; they move by the silence before it starts.
            if (null !== $voice && \is_array($cues = $block['meta']['cues'] ?? null) && [] !== $cues) {
                $scene['cues'] = array_map(static fn (array $c): array => [
                    'text' => (string) $c['text'],
                    'start' => round((float) $c['start'] + self::VOICE_LEAD, 2),
                    'end' => round((float) $c['end'] + self::VOICE_LEAD, 2),
                ], array_values($cues));
            }
            // A newspaper clipping (meta.clipping: boxes on the image, cues in seconds of narration) gets
            // otio-bundle's `clipping` layout; its cues move by the silence before the narration starts.
            if (null !== $voice && \is_array($clipping = $block['meta']['clipping'] ?? null)) {
                $clipping = self::shiftCues($clipping, self::VOICE_LEAD);
                $scene = ['layout' => 'clipping', 'clipping' => $clipping] + $scene;
                // Hold the scene until the pull quote has been up long enough to read, before the dissolve.
                if (isset($clipping['pullAt'])) {
                    $seconds = max($seconds, round($clipping['pullAt'] + self::PULL_QUOTE_SECONDS + self::CROSSFADE_SECONDS, 2));
                }
            }
            $clips[] = $this->clip($block['title'] ?? '', $ref, $seconds, $scene, $voice);
        }

        $roll = $this->creditRoll($story, $mediaBlocks);
        $clips[] = $this->clip($story['title'], end($mediaBlocks)['media'][0]['ref'], $roll['seconds'], [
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

            // No per-photo credit on screen: "Waverly Public Library" under a drugstore reads as the
            // subject. Contributors are thanked in the rolling credits instead.
            return ['id' => $ref, 'url' => $url, 'kind' => 'image'];
        };
    }

    /**
     * Rolling end credits, in sections: the photographs shown, then the newspapers, each grouped by the collection
     * they come from (a resource's `collection`, else its whole `credit`) and listing what each one is in the film,
     * its year and who made it (`by`); then one note on rights; then the story's sources; then `meta.thanks`.
     *
     * Photos in the public domain or under an open licence are covered by a single rights line naming the licences
     * used (CC BY asks for the licence to be named); anything used by permission is named with its terms, so the
     * note never claims more than is true; `meta.assetsUrl`, when given, says where each one is listed in full.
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
        $groups = ['Photographs' => [], 'Newspapers' => []];
        $licences = $restricted = $seen = [];
        $open = false;
        foreach ($mediaBlocks as $block) {
            $ref = $block['media'][0]['ref'];
            if (isset($seen[$ref])) {
                continue;
            }
            $seen[$ref] = true;
            $resource = $story['resources'][$ref] ?? [];
            $section = 'page' === ($resource['type'] ?? null) ? 'Newspapers' : 'Photographs';
            $collection = trim((string) ($resource['collection'] ?? $resource['credit'] ?? ''));
            $by = isset($resource['collection']) ? (string) ($resource['by'] ?? '') : '';
            $when = (string) ($resource['year'] ?? $resource['when']['start'] ?? '');
            $groups[$section][$collection][] = array_filter([
                // A year the credit already gives ("North Iowa Times, January 29, 1868") is not said twice.
                'when' => '' !== $when && str_contains($by, $when) ? '' : $when,
                'title' => (string) ($block['title'] ?? $resource['title'] ?? ''),
                'by' => $by,
            ], static fn (string $v): bool => '' !== $v);
            $rights = trim((string) ($resource['rights'] ?? ''));
            if ('' === $rights) {
                continue;
            }
            if (preg_match('~\b(CC0|CC BY(?:-SA)?\s*[\d.]+)~i', $rights, $m)) {
                $open = true;
                $licences[strtoupper($m[1])] = strtoupper($m[1]);
            } elseif (preg_match('~public domain|no known restrictions~i', $rights)) {
                $open = true;
            } else {
                $restricted[$rights][$collection][] = $block['title'] ?? $ref;
            }
        }
        $roll = [];
        foreach ($groups as $heading => $byCollection) {
            if ([] !== $byCollection) {
                $roll[] = ['heading' => $heading, 'groups' => array_map(
                    static fn (string $name, array $items): array => array_filter(['name' => $name, 'items' => $items]),
                    array_map('strval', array_keys($byCollection)),
                    array_values($byCollection),
                )];
            }
        }
        $note = [];
        foreach ($restricted as $rights => $byCollection) {
            $what = [];
            foreach ($byCollection as $collection => $titles) {
                // "Project Des Moines photographs" when the terms name the collection, else the titles.
                $what[] = '' !== $collection && str_contains($rights, $collection) ? '' : implode(', ', $titles);
            }
            $what = implode(', ', array_filter($what));
            $note[] = rtrim('' === $what ? $rights : $what.': '.$rights, '.').'.';
        }
        if ($open) {
            sort($licences);
            $note[] = ([] === $restricted ? 'All photographs are' : 'The others are').' in the public domain'
                .([] === $licences ? '.' : ' or openly licensed: '.implode(', ', $licences).'.');
        }
        if (\is_string($url = $story['meta']['assetsUrl'] ?? null) && '' !== $url) {
            $note[] = 'Every photograph and source, with its licence: '.$url;
        }
        if ([] !== $note) {
            $roll[] = ['heading' => 'Rights', 'lines' => $note];
        }
        if (($labels = array_column($story['credits'] ?? [], 'label')) !== []) {
            $roll[] = ['heading' => 'Sources', 'lines' => $labels];
        }
        if (($thanks = array_values(array_filter((array) ($story['meta']['thanks'] ?? []), 'is_string'))) !== []) {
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
