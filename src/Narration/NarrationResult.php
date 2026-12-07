<?php

declare(strict_types=1);

namespace Survos\DocentBundle\Narration;

/** The model's narration of one tour stop: its source text retold for the ear, laid over the stop's photos. */
final readonly class NarrationResult implements \JsonSerializable
{
    /**
     * @param list<NarrationScene> $scenes
     * @param list<string>         $addedContext sentences whose facts are not in the source text
     */
    public function __construct(
        public string $title,
        public string $dek,
        public array $scenes,
        public array $addedContext,
    ) {
    }

    public function jsonSerialize(): array
    {
        return [
            'title' => $this->title,
            'dek' => $this->dek,
            'scenes' => array_map(static fn (NarrationScene|array $s) => $s instanceof NarrationScene ? $s->jsonSerialize() : $s, $this->scenes),
            'addedContext' => $this->addedContext,
        ];
    }
}
