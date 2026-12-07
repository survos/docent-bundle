<?php

declare(strict_types=1);

namespace Survos\DocentBundle\Playback;

use Survos\DocentBundle\Timeline\StoryTimeline;
use Survos\OtioBundle\Playback\RemotionProjector;

/**
 * A story-contract (story.v1) document as otio-bundle player data, in one call: the story's OTIO
 * timeline (StoryTimeline), projected for the browser player with the story's own resources as media.
 */
final class StoryPlayback
{
    public function __construct(
        private readonly StoryTimeline $timelines,
        private readonly RemotionProjector $projector,
    ) {
    }

    /**
     * @param array<string, mixed> $story a story.v1 document, resources filled
     *
     * @return array<string, mixed> mountOtioPlayer()'s projection
     */
    public function projection(array $story): array
    {
        return $this->projector->project($this->timelines->timeline($story), $this->timelines->resolver($story));
    }
}
