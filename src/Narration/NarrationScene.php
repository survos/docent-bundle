<?php

declare(strict_types=1);

namespace Survos\DocentBundle\Narration;

/** One scene of a narrated stop: a photo of the stop on screen while the narrator speaks. */
final readonly class NarrationScene implements \JsonSerializable
{
    public function __construct(
        /** The photo's seq, one of the photos sent to the model. */
        public int $photo,
        /** Lower-third title, six words at most. */
        public string $title,
        /** What the narrator says over this photo. */
        public string $narration,
    ) {
    }

    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
