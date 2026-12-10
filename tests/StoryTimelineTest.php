<?php

declare(strict_types=1);

namespace Survos\DocentBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\DocentBundle\Playback\StoryPlayback;
use Survos\DocentBundle\Timeline\StoryTimeline;
use Survos\OtioBundle\Playback\RemotionProjector;

final class StoryTimelineTest extends TestCase
{
    /** A small walking tour: a chapter, two photographed stops, one without a picture. */
    private function story(array $voice = []): array
    {
        return [
            'id' => 'curatescape:desmoines:1',
            'title' => 'Corners of Old Downtown',
            'subtitle' => 'Des Moines',
            'resources' => [
                'stop-1' => ['thumb' => 'https://example.org/1.jpg', 'year' => 1910, 'credit' => 'State Historical Society', 'rights' => 'CC BY-SA 4.0'],
                'stop-2' => ['image' => 'https://example.org/2.jpg', 'year' => 1955, 'credit' => 'State Historical Society'],
                'stop-3' => ['year' => 1999],
            ],
            'blocks' => [
                ['type' => 'section', 'title' => 'Court Avenue'],
                ['title' => 'The Hotel Savery', 'body' => 'Built for travelling salesmen.', 'media' => [['ref' => 'stop-1']]] + $voice,
                ['title' => 'No picture', 'body' => 'Skipped.', 'media' => [['ref' => 'stop-3']]],
                ['title' => 'The Fire Station', 'body' => str_repeat('A long Curatescape stop keeps going. ', 30), 'media' => [['ref' => 'stop-2']]],
            ],
            'credits' => [['label' => 'Story: Des Moines Historical']],
        ];
    }

    public function testTourBecomesTitleChapterScenesAndCredits(): void
    {
        $projection = (new StoryPlayback(new StoryTimeline(), new RemotionProjector()))->projection($this->story());
        $clips = $projection['clips'];
        usort($clips, static fn (array $a, array $b) => $a['startFrame'] <=> $b['startFrame']);

        self::assertSame(['title', 'title', 'lower-third', 'lower-third', 'credits'], array_column($clips, 'layout'));
        self::assertSame('https://example.org/1.jpg', $clips[2]['url'], 'Curatescape stops show their thumb');
        self::assertSame('https://example.org/2.jpg', $clips[3]['url']);
        // Neighbouring scenes overlap for the dissolve.
        self::assertLessThan($clips[2]['startFrame'] + $clips[2]['durationFrames'], $clips[3]['startFrame']);
        self::assertSame(30.0, (float) $projection['fps']);
    }

    public function testLongStopTextIsExcerptedAndCreditsNameContributors(): void
    {
        $timelines = new StoryTimeline();
        $report = $timelines->narrationReport($this->story());

        self::assertTrue($report[2]['excerpted']);
        self::assertLessThanOrEqual(45, $report[2]['words']);
        self::assertFalse(StoryTimeline::isNarrated($this->story()));

        $json = $timelines->timeline($this->story())->toJson();
        self::assertStringContainsString('State Historical Society', $json);
        self::assertStringContainsString('CC BY-SA 4.0', $json);
    }

    public function testRightsAreOneNoteThatNamesTheLicencesAndAnyPhotoUsedByPermission(): void
    {
        $story = $this->story();
        $story['resources']['stop-2']['rights'] = 'Courtesy of the Society';
        $story['meta']['assetsUrl'] = 'https://example.org/stop#assets';
        $projection = (new StoryPlayback(new StoryTimeline(), new RemotionProjector()))->projection($story);
        $credits = array_values(array_filter($projection['clips'], static fn (array $c) => 'credits' === ($c['layout'] ?? null)))[0]['caption'];
        $sections = explode("\n\n", $credits);

        self::assertStringStartsWith("Photographs\nState Historical Society", $sections[0]);
        self::assertStringNotContainsString('CC BY-SA', $sections[0], 'no licence line under each credit');
        $rights = array_values(array_filter($sections, static fn (string $s) => str_starts_with($s, 'Rights')))[0];
        self::assertStringContainsString(': Courtesy of the Society.', $rights);
        self::assertStringContainsString('The others are in the public domain or openly licensed: CC BY-SA 4.0.', $rights);
        self::assertStringEndsWith('Every photograph and source, with its licence: https://example.org/stop#assets', $rights);
    }

    public function testRollGroupsPhotosAndNewspapersByCollectionAndEndsWithThanks(): void
    {
        $story = $this->story();
        $story['resources']['stop-1'] += ['collection' => 'Fortepan US', 'by' => 'Pearl Scherrman'];
        $story['resources']['stop-2'] = ['type' => 'page', 'collection' => 'Chronicling America', 'by' => 'North Iowa Times, January 29, 1868, page 3', 'year' => 1868] + $story['resources']['stop-2'];
        $story['meta']['thanks'] = ['Fortepan US and the families who shared their photographs'];
        $projection = (new StoryPlayback(new StoryTimeline(), new RemotionProjector()))->projection($story);
        $roll = array_values(array_filter($projection['clips'], static fn (array $c) => 'credits' === ($c['layout'] ?? null)))[0]['roll'];

        self::assertSame(['Photographs', 'Newspapers', 'Rights', 'Sources', 'Thanks'], array_column($roll, 'heading'));
        self::assertSame('Fortepan US', $roll[0]['groups'][0]['name']);
        self::assertSame('Pearl Scherrman', $roll[0]['groups'][0]['items'][0]['by']);
        self::assertSame('Chronicling America', $roll[1]['groups'][0]['name']);
        self::assertArrayNotHasKey('when', $roll[1]['groups'][0]['items'][0], 'the year is already in the credit');
        self::assertSame(['Fortepan US and the families who shared their photographs'], $roll[4]['lines']);
    }

    public function testVoicedSceneAddsNarrationTrackAndLastsAsLongAsItsAudio(): void
    {
        $story = $this->story(['meta' => ['voice' => ['src' => 'https://example.org/n1.mp3', 'seconds' => 9.5, 'voice' => 'omnivoice-2101']]]);
        $projection = (new StoryPlayback(new StoryTimeline(), new RemotionProjector()))->projection($story);

        $audio = array_values(array_filter($projection['clips'], static fn (array $c) => 'audio' === $c['kind']));
        self::assertCount(1, $audio);
        self::assertSame('https://example.org/n1.mp3', $audio[0]['url']);
        self::assertSame((int) round(9.5 * 30), $audio[0]['durationFrames']);
    }

    public function testTimedCaptionsMoveByTheLeadInAndReachThePlayer(): void
    {
        $story = $this->story(['meta' => ['voice' => ['src' => 'https://example.org/n1.mp3', 'seconds' => 9.5, 'voice' => 'omnivoice-2101'],
            'cues' => [['text' => 'Built for travelling salesmen.', 'start' => 0.0, 'end' => 4.2]]]]);
        $projection = (new StoryPlayback(new StoryTimeline(), new RemotionProjector()))->projection($story);

        $scene = array_values(array_filter($projection['clips'], static fn (array $c) => 'The Hotel Savery' === $c['name'] && 'image' === $c['kind']))[0];
        self::assertSame([['text' => 'Built for travelling salesmen.', 'start' => 0.8, 'end' => 5.0]], $scene['cues']);
    }

    public function testClippingSceneGetsItsLayoutWithCuesAfterTheLeadIn(): void
    {
        $clipping = ['width' => 947, 'height' => 853, 'headline' => [[80, 48, 848, 50]], 'headlineAt' => 5.1,
            'lines' => [['box' => [510, 493, 404, 49], 'start' => 6.0, 'end' => 7.2]], 'quote' => 'Two boats already', 'pullAt' => 8.0];
        $story = $this->story(['meta' => ['voice' => ['src' => 'https://example.org/n1.mp3', 'seconds' => 9.5, 'voice' => 'omnivoice-2101'], 'clipping' => $clipping]]);
        $projection = (new StoryPlayback(new StoryTimeline(), new RemotionProjector()))->projection($story);

        $scene = array_values(array_filter($projection['clips'], static fn (array $c) => 'clipping' === $c['layout']));
        self::assertCount(1, $scene);
        self::assertSame(5.9, $scene[0]['clipping']['headlineAt']);
        self::assertSame(6.8, $scene[0]['clipping']['lines'][0]['start']);
        self::assertSame(8.8, $scene[0]['clipping']['pullAt']);
        // The quote comes at the end of the narration, so the scene is held for the pull quote.
        self::assertSame((int) round((8.8 + 4.0 + 1.2) * 30), $scene[0]['durationFrames']);
    }

    public function testClippingSpeakerMovesWithTheOtherCues(): void
    {
        $clipping = ['width' => 900, 'height' => 800, 'lines' => [['box' => [0, 0, 10, 10], 'start' => 2.0, 'end' => 3.0]], 'quote' => 'q', 'pullAt' => 4.0,
            'speaker' => ['quote' => 'In my judgment', 'attribution' => 'Gov. Stone', 'portrait' => null, 'at' => 4.0, 'end' => 7.5]];
        $story = $this->story(['meta' => ['voice' => ['src' => 'https://example.org/n1.mp3', 'seconds' => 9.5, 'voice' => 'omnivoice-2101'], 'clipping' => $clipping]]);
        $projection = (new StoryPlayback(new StoryTimeline(), new RemotionProjector()))->projection($story);

        $scene = array_values(array_filter($projection['clips'], static fn (array $c) => 'clipping' === $c['layout']))[0];
        self::assertSame([4.8, 8.3], [$scene['clipping']['speaker']['at'], $scene['clipping']['speaker']['end']]);
    }

    public function testFacesAnchorTheCameraMove(): void
    {
        // The 1965 courthouse photo: two faces near the top, at the left and right edges.
        $faces = [[0.080, 0.113, 0.145, 0.178], [0.804, 0.129, 0.871, 0.197]];
        $in = StoryTimeline::motion(['faces' => $faces], 0);
        self::assertSame([47.6, 15.5], [$in['toX'], $in['toY']]);
        self::assertSame([1.0, 1.06], [$in['fromScale'], $in['toScale']]); // wide apart: barely zoom

        $one = StoryTimeline::motion(['faces' => [[0.56, 0.40, 0.64, 0.53]]], 1);
        self::assertSame([1.4, 1.0, 60.0, 46.5], [$one['fromScale'], $one['toScale'], $one['fromX'], $one['fromY']]);

        self::assertSame(StoryTimeline::motion([], 3), StoryTimeline::motion(['faces' => []], 3));
    }

    public function testStoryWithoutPicturesIsRefused(): void
    {
        $this->expectException(\DomainException::class);
        (new StoryTimeline())->timeline(['id' => 'x', 'title' => 'Empty', 'resources' => [], 'blocks' => [['title' => 'a', 'media' => [['ref' => 'nope']]]]]);
    }
}
