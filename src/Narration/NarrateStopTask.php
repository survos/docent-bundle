<?php

declare(strict_types=1);

namespace Survos\DocentBundle\Narration;

use Survos\AiWorkflowBundle\Task\AbstractPromptTask;
use Survos\AiWorkflowBundle\Task\AnalysisTaskInterface;
use Survos\AiWorkflowBundle\Task\AsTask;
use Survos\ClaimsBundle\Service\RawClaim;
use Survos\DataContracts\Workflow\ContextSubjectInterface;
use Survos\DataContracts\Workflow\WorkflowSubjectInterface;
use Symfony\AI\Agent\AgentInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Text to narration for one tour stop: the stop's long description retold as about 90 seconds of
 * spoken narration, split across the stop's own photos. Same rules as zm's story narrator, but a
 * stop at a time and from the source text alone.
 *
 * Subject context: title, lede, description, photos [{seq, caption, credit}]. The result is one
 * ai:narration claim (the whole narration) plus one ai:narrationAddedContext claim per sentence
 * a reviewer must check; a narration is a draft until reviewed.
 */
#[AsTask('Retell a tour stop\'s description as a short spoken narration over its photos.', self::class)]
final class NarrateStopTask extends AbstractPromptTask implements AnalysisTaskInterface
{
    public const string TASK = 'narrate_stop';
    public const string VERSION = '1.0';
    public const string PRED_NARRATION = 'ai:narration';
    public const string PRED_ADDED_CONTEXT = 'ai:narrationAddedContext';

    public function __construct(#[Autowire(service: 'ai.agent.narration')] ?AgentInterface $agent = null)
    {
        parent::__construct($agent);
    }

    public function isConfigured(): bool
    {
        return null !== $this->agent;
    }

    protected function inputs(WorkflowSubjectInterface $subject): array
    {
        if (!$subject instanceof ContextSubjectInterface) {
            return [];
        }
        $c = $subject->getWorkflowContext();
        $description = trim((string) ($c['description'] ?? ''));
        $photos = array_values(array_filter($c['photos'] ?? [], static fn (mixed $p) => \is_array($p) && isset($p['seq'])));

        // Nothing to retell, or nothing to show it over.
        return '' === $description || [] === $photos ? [] : [
            'title' => (string) ($c['title'] ?? ''),
            'lede' => (string) ($c['lede'] ?? ''),
            'description' => $description,
            'photos' => $photos,
            'seconds' => (int) ($c['seconds'] ?? 90),
        ];
    }

    /** The prompts read the stop's fields directly ({{ description }}, {{ photos }}). */
    protected function promptContext(array $inputs, array $context = []): array
    {
        return $inputs + parent::promptContext($inputs, $context);
    }

    protected function responseFormatClass(): string
    {
        return NarrationResult::class;
    }

    protected function systemPromptTemplate(): string
    {
        return '@SurvosDocent/ai/narrate_stop/system.html.twig';
    }

    protected function userPromptTemplate(): string
    {
        return '@SurvosDocent/ai/narrate_stop/user.html.twig';
    }

    protected function claimsFromData(array $data): array
    {
        $tokens = $data['_tokens'] ?? null;
        unset($data['_tokens']);
        $claims = [new RawClaim(self::PRED_NARRATION, $data + ['reviewed' => false])];
        foreach ($data['addedContext'] ?? [] as $sentence) {
            if (\is_string($sentence) && '' !== trim($sentence)) {
                $claims[] = new RawClaim(self::PRED_ADDED_CONTEXT, trim($sentence), 50, 'not in the source text');
            }
        }

        return $claims;
    }
}
