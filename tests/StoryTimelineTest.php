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
        self::assertStringContainsString("\nCourtesy of the Society.", $rights);
        self::assertStringContainsString('The State Historical Society pictures are in the public domain or openly licensed (CC BY-SA 4.0).', $rights);
        self::assertStringEndsWith('Every picture and source, with its licence: https://example.org/stop#assets', $rights);
    }

    public function testRollNamesEachMakerOnceAndListsNewspaperSourcesByDate(): void
    {
        $story = $this->story();
        $story['resources']['stop-1'] += ['collection' => 'Fortepan US', 'by' => 'Pearl Scherrman, Fortepan US, 1910'];
        $story['resources']['stop-2'] = ['type' => 'page', 'collection' => 'Chronicling America', 'by' => 'North Iowa Times, January 29, 1868, page 3', 'year' => 1868] + $story['resources']['stop-2'];
        $story['credits'] = [
            ['label' => 'North Iowa Times (McGregor, Iowa), January 29, 1868, page 3: "A new hotel" (continued)'],
            ['label' => 'North Iowa Times (McGregor, Iowa), January 29, 1868, page 3: "A new hotel"'],
            ['label' => 'North Iowa Times, September 2, 1867: "Railroad reaches town"'],
            ['label' => 'Pearl Scherrman, family album, 1910'],
            ['label' => 'Story: Des Moines Historical'],
        ];
        $story['meta']['thanks'] = ['Fortepan US and the families who shared their photographs'];
        $projection = (new StoryPlayback(new StoryTimeline(), new RemotionProjector()))->projection($story);
        $roll = array_values(array_filter($projection['clips'], static fn (array $c) => 'credits' === ($c['layout'] ?? null)))[0]['roll'];

        self::assertSame(['Photographs', 'From the North Iowa Times', 'Other sources', 'Rights', 'Thanks'], array_column($roll, 'heading'));
        self::assertSame('Fortepan US', $roll[0]['groups'][0]['name']);
        self::assertSame(['by' => 'Pearl Scherrman', 'when' => '1910'], $roll[0]['groups'][0]['items'][0], 'the maker, not the whole credit');
        self::assertCount(1, $roll[0]['groups'], 'a newspaper page is credited as a source, not a photograph');

        $story['resources']['stop-2']['type'] = 'map';
        $story['resources']['stop-2']['collection'] = 'U.S. Census Bureau';
        $projection = (new StoryPlayback(new StoryTimeline(), new RemotionProjector()))->projection($story);
        $roll2 = array_values(array_filter($projection['clips'], static fn (array $c) => 'credits' === ($c['layout'] ?? null)))[0]['roll'];
        self::assertSame(['Fortepan US'], array_column($roll2[0]['groups'], 'name'), 'a map is not a photograph, and adds no "staff photographers"');
        self::assertSame([
            ['when' => 'Sept. 2, 1867', 'title' => '"Railroad reaches town"'],
            ['when' => 'Jan. 29, 1868', 'title' => '"A new hotel"'],
        ], $roll[1]['groups'][0]['items'], 'in date order, the paper named once, a continued article once');
        self::assertSame(['Story: Des Moines Historical'], $roll[2]['lines'], 'the photograph\'s own record is not listed again');
        self::assertSame(['Fortepan US and the families who shared their photographs'], $roll[4]['lines']);
    }

    public function testAPermissionNoteIsLeftOutWhenTheThanksGiveIt(): void
    {
        $story = $this->story();
        $story['resources']['stop-2'] += ['collection' => 'Rappahannock News', 'rights' => 'Used by permission of the Rappahannock News'];
        $story['meta']['thanks'] = ['The Rappahannock News, for permission to use its pages'];
        $projection = (new StoryPlayback(new StoryTimeline(), new RemotionProjector()))->projection($story);
        $roll = array_values(array_filter($projection['clips'], static fn (array $c) => 'credits' === ($c['layout'] ?? null)))[0]['roll'];
        $rights = array_values(array_filter($roll, static fn (array $s) => 'Rights' === $s['heading']))[0]['lines'];

        self::assertSame(['The State Historical Society pictures are in the public domain or openly licensed (CC BY-SA 4.0).'], $rights);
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

    public function testTheScriptDirectsTheCameraWithFocusAndMove(): void
    {
        $faces = ['faces' => [[0.158, 0.115, 0.21, 0.2], [0.869, 0.417, 0.906, 0.477]]];

        // focus= wins over the faces; move= says how.
        self::assertSame(
            ['fromScale' => 1.0, 'toScale' => 1.12, 'fromX' => 45.0, 'toX' => 45.0, 'fromY' => 20.0, 'toY' => 20.0],
            StoryTimeline::motion($faces, 1, ['focus' => '45,20', 'move' => 'push-in/slow']),
        );
        self::assertSame(
            ['fromScale' => 1.25, 'toScale' => 1.0, 'fromX' => 30.0, 'toX' => 30.0, 'fromY' => 10.0, 'toY' => 10.0],
            StoryTimeline::motion([], 0, ['focus' => '30,10', 'move' => 'pull-out']),
        );
        // A pan travels either side of the focus at the move's zoom.
        self::assertSame(
            ['fromScale' => 1.25, 'toScale' => 1.25, 'fromX' => 65.0, 'toX' => 35.0, 'fromY' => 50.0, 'toY' => 50.0],
            StoryTimeline::motion([], 0, ['move' => 'pan-left']),
        );
        // Focus alone alternates like faces: push in on even shots, ease out on odd ones.
        self::assertSame(1.25, StoryTimeline::motion([], 2, ['focus' => '45,20'])['toScale']);
        self::assertSame(1.0, StoryTimeline::motion([], 3, ['focus' => '45,20'])['toScale']);
        // No notes: unchanged (faces, then stock moves).
        self::assertSame(StoryTimeline::motion($faces, 1), StoryTimeline::motion($faces, 1, []));
    }

    public function testAMapResourcePlaysAsTheMapLayout(): void
    {
        $story = $this->story();
        $story['resources']['growth'] = ['type' => 'map', 'image' => '/maps/us-counties-10m.json', 'byline' => 'U.S. Census Bureau', 'map' => [
            'area' => ['51', '24', '11'], 'fit' => '51', 'counties' => ['51157', ['fips' => '51107', 'side' => 'right']],
            'years' => ['1950', '2020'], 'data' => '/maps/census/counties-51.json', 'places' => [['name' => 'Washington', 'lon' => -77.04, 'lat' => 38.9]],
        ]];
        $story['blocks'][] = ['title' => 'Staying rural', 'body' => 'Loudoun grew from 21,147 to 420,959.', 'media' => [['ref' => 'growth']]];
        $projection = (new StoryPlayback(new StoryTimeline(), new RemotionProjector()))->projection($story);

        $maps = array_values(array_filter($projection['clips'], static fn (array $c) => 'map' === $c['layout']));
        self::assertCount(1, $maps);
        $map = $maps[0]['map'];
        self::assertSame('/maps/us-counties-10m.json', $map['shapes']['url']);
        self::assertSame('/maps/census/counties-51.json', $map['data']['url']);
        self::assertSame(['51'], $map['fit']);
        self::assertSame([['fips' => '51157'], ['fips' => '51107', 'side' => 'right']], $map['counties']);
        self::assertSame([1950, 2020], $map['years']);
        self::assertSame('U.S. Census Bureau', $maps[0]['credit']);
        $credits = array_values(array_filter($projection['clips'], static fn (array $c) => 'credits' === $c['layout']));
        self::assertSame('https://example.org/2.jpg', $credits[0]['url'], 'the credits roll over a picture, not the map data');
        self::assertNull(StoryTimeline::mapScene(['type' => 'image', 'image' => '/a.jpg', 'map' => []]), 'only a map resource');
    }
}
