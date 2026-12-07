# Survos Docent Bundle

A docent walks you through a collection and tells you about each piece. This bundle does that for
a [story-contract](https://github.com/tacman/story-contract) (story.v1) document: a tour, an
exhibit or a photo story becomes a narrated picture show, built as an OTIO timeline and played by
[otio-bundle](../otio-bundle)'s browser player.

It owns the presentation, not the story. Stories come from wherever the app gets them:
exhibit-bundle's `/stories` (folio `story` cores, such as Harvest's Curatescape tours), a bookmark
folder turned into a story, or a document the app builds itself.

## What a story becomes

- A **title card** over the first photo, with `subtitle` and `dek`.
- One **scene** per media block, in order: the block's photo with a slow Ken Burns move, its
  `title` and year as a lower third, and its `body` as closed captions. Long source text (a
  Curatescape stop runs to pages) is cut to its opening sentences, 45 words at most.
- A **chapter card** for each `section` block.
- **Rolling credits**: every photo shown, grouped by contributor, then rights and the story's own
  `credits`.
- Neighbouring scenes **dissolve** into each other (A/B roll).
- A block with `meta.voice` (`src`, `seconds`, `voice`) is **voiced**: a Narration audio track plays
  it, and the scene lasts as long as its audio. Without a voice, a scene is held long enough to
  read its caption.

Blocks whose resource has no `image` or `thumb` are skipped, not fatal. A story with no pictures at
all is refused with a `DomainException`.

## Use

```bash
composer require survos/docent-bundle
```

```php
use Survos\DocentBundle\Playback\StoryPlayback;

#[Route('/tours/{id}/movie.json')]
public function movie(string $id, StoryPlayback $playback): JsonResponse
{
    return new JsonResponse($playback->projection($this->stories->find($id)));
}
```

```js
import { mountOtioPlayer } from '@survos/otio-bundle/player';

const projection = await (await fetch(url)).json();
const player = mountOtioPlayer(element, projection);
```

`StoryTimeline::timeline($story)` returns the OTIO `Timeline` itself, for an `.otio` download or
an offline render (otio-bundle's `RemotionRenderer`). `narrationReport($story)` lists each scene's
caption, word counts and seconds, for a transcript.

## Next

Narration and voices: zm's `StoryNarrator` (an LLM drafts short spoken narration per scene) and
`StoryVoice`, with rph's `src/Voice` engines (VoiceStudio, OpenAI, macOS `say`). See
`rut/docs/PLAN-story-movies-and-voices.md`.

The timeline started as zm's `App\Story\StoryTimeline`.
